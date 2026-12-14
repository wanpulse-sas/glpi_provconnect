"""Publish only the checked-out, validated Bitbucket master commit."""
import base64
import hashlib
import json
import os
import re
import subprocess
import sys
import tempfile
import time
import urllib.request
import xml.etree.ElementTree as ET
from contextlib import contextmanager
from pathlib import Path

from check_package import check_package

REPO = "wanpulse-sas/glpi_provconnect"
API = "https://api.github.com"
REMOTE = f"https://github.com/{REPO}.git"
MASTER = "refs/heads/master"


def git(*args, env=None):
    return subprocess.check_output(["git", *args], env=env, text=True).strip()


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


def validate_checkout():
    require(os.environ["BITBUCKET_REPO_FULL_NAME"] == "wanpulse/glpi-plugin", "Wrong repository")
    require(os.environ["BITBUCKET_BRANCH"] == "master" and not os.getenv("BITBUCKET_PR_ID"),
            "Publication is restricted to master")
    sha = os.environ["BITBUCKET_COMMIT"]
    require(re.fullmatch("[0-9a-f]{40}", sha) and git("rev-parse", "HEAD") == sha,
            "Unexpected checkout")
    require(git("rev-parse", "--is-shallow-repository") == "false", "Full history required")
    require(git("ls-remote", "--exit-code", "origin", MASTER).split()[0] == sha,
            "This pipeline no longer targets the current Bitbucket master")
    return sha


def request(token, path, method="GET", data=None):
    url = (API if path.startswith("/app/") or path.startswith("/installation/") else
           f"{API}/repos/{REPO}") + path
    headers = {"Authorization": f"Bearer {token}", "Accept": "application/vnd.github+json"}
    if isinstance(data, bytes):
        url = url.replace("api.github.com", "uploads.github.com", 1)
        headers["Content-Type"] = "application/octet-stream"
    elif data is not None:
        headers["Content-Type"] = "application/json"
        data = json.dumps(data).encode()
    req = urllib.request.Request(url, data=data, method=method, headers=headers)
    with urllib.request.urlopen(req, timeout=60) as response:
        return json.loads(response.read() or b"null")


def encode(value):
    return base64.urlsafe_b64encode(value).rstrip(b"=")


@contextmanager
def installation():
    now = int(time.time())
    claims = {"iat": now - 60, "exp": now + 540, "iss": os.environ["GITHUB_APP_CLIENT_ID"]}
    payload = encode(b'{"alg":"RS256","typ":"JWT"}') + b"." + encode(json.dumps(claims).encode())
    with tempfile.NamedTemporaryFile() as key:
        key.write(base64.b64decode(os.environ.pop("GITHUB_APP_PRIVATE_KEY_BASE64"), validate=True))
        key.flush()
        signature = subprocess.check_output(["openssl", "dgst", "-sha256", "-sign", key.name],
                                            input=payload)
    jwt = (payload + b"." + encode(signature)).decode()
    app = request(jwt, "/installation")
    permissions = {"contents": "write"}
    if app["permissions"].get("workflows") == "write":
        permissions["workflows"] = "write"
    response = request(jwt, f"/app/installations/{app['id']}/access_tokens", "POST",
                       {"repositories": ["glpi_provconnect"], "permissions": permissions})
    token = response["token"]
    try:
        require([r["full_name"] for r in response["repositories"]] == [REPO],
                "Unexpected installation scope")
        yield token
    finally:
        request(token, "/installation/token", "DELETE")


def github_git(token, *args):
    helper = '!f() { if test "$1" = get; then echo username=x-access-token; echo "password=$GLPI_TOKEN"; fi; }; f'
    return git("-c", "credential.helper=", "-c", "credential.helper=" + helper,
               "-c", "credential.interactive=false", "-c", "push.recurseSubmodules=no",
               *args, env={**os.environ, "GIT_TERMINAL_PROMPT": "0", "GLPI_TOKEN": token})


def current(token):
    return github_git(token, "ls-remote", "--exit-code", REMOTE, MASTER).split()[0]


def sync(token, sha):
    previous = current(token)
    if previous != sha:
        git("merge-base", "--is-ancestor", previous, sha)
        github_git(token, "push", "--no-force", "--no-follow-tags", REMOTE, f"{sha}:{MASTER}")
    require(current(token) == sha, "GitHub master verification failed")
    print("Verified GitHub master", sha)


def release(token, sha):
    require(current(token) == sha, "Synchronize master first")
    require(Path("dist/commit.txt").read_text().strip() == sha, "Wrong artifact commit")
    version, archive, checksum = check_package()
    require(version == os.environ["RELEASE_VERSION"], "Version mismatch")
    url = f"https://github.com/{REPO}/releases/download/{version}/{archive.name}"
    require(ET.parse("provconnect/provconnect.xml").findtext("versions/version/download_url") == url,
            "Incorrect Marketplace URL")
    notes = Path("CHANGELOG.md").read_text(encoding="utf-8").split(f"## {version}\n")
    require(len(notes) == 2, "Missing or duplicate changelog section")
    body = notes[1].split("\n## ", 1)[0].strip()
    require(body, "Empty release notes")
    page = 1
    while True:
        existing = request(token, f"/releases?per_page=100&page={page}")
        require(all(r["tag_name"] != version for r in existing), "Release already exists")
        if len(existing) < 100:
            break
        page += 1
    # Creating the exact ref fails on any pre-existing tag, including annotated tags.
    request(token, "/git/refs", "POST", {"ref": f"refs/tags/{version}", "sha": sha})
    draft = request(token, "/releases", "POST", {
        "tag_name": version, "target_commitish": sha, "draft": True,
        "name": f"ProvConnect for GLPI {version}", "body": body})
    path = f"/releases/{draft['id']}"
    for file in (archive, checksum):
        data = file.read_bytes()
        asset = request(token, f"{path}/assets?name={file.name}", "POST", data)
        require(asset["digest"] == "sha256:" + hashlib.sha256(data).hexdigest(),
                "Uploaded asset checksum mismatch")
    require(request(token, f"/git/ref/tags/{version}")["object"]["sha"] == sha, "Tag changed")
    published = request(token, path, "PATCH", {"draft": False})
    require(not published["draft"] and published["tag_name"] == version, "Release verification failed")
    print(published["html_url"])


if __name__ == "__main__":
    action = {"sync": sync, "release": release}[sys.argv[1]]
    commit = validate_checkout()
    if action is release:
        require(Path("tools/build-release.php").is_file(),
                "GitHub releases require the plugin release builder")
    with installation() as access_token:
        action(access_token, commit)
