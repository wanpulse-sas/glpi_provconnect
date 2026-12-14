"""Exercise the mirror against a temporary bare repository, without network access."""
import hashlib
import os
import subprocess
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

import github


class MirrorTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        previous = os.getcwd()
        os.chdir(temp.name)
        self.addCleanup(os.chdir, previous)
        self.remote = Path("mirror.git").resolve().as_posix()
        stub = patch.object(github, "REMOTE", self.remote)
        stub.start()
        self.addCleanup(stub.stop)
        github.git("init", "--bare", self.remote)
        github.git("init", "-b", "master")
        github.git("config", "user.name", "CI Test")
        github.git("config", "user.email", "test@example.invalid")
        github.git("commit", "--allow-empty", "-m", "base")
        github.git("push", self.remote, "master")
        github.git("branch", "feature")
        github.git("commit", "--allow-empty", "-m", "next")
        github.git("tag", "-a", "1.2.3", "-m", "test")
        github.git("config", "push.followTags", "true")
        self.tip = github.git("rev-parse", "HEAD")

    def test_only_master_and_retry(self):
        github.sync("test", self.tip)
        github.sync("test", self.tip)
        self.assertEqual(github.git("ls-remote", "--refs", self.remote),
                         self.tip + "\trefs/heads/master")

    def test_divergence(self):
        github.git("checkout", "feature")
        github.git("commit", "--allow-empty", "-m", "diverged")
        other = github.git("rev-parse", "HEAD")
        github.git("push", "--no-follow-tags", self.remote, "HEAD:master")
        with self.assertRaises(subprocess.CalledProcessError):
            github.sync("test", self.tip)
        self.assertEqual(github.current("test"), other)

    def test_non_master(self):
        with patch.object(os, "environ", {"BITBUCKET_REPO_FULL_NAME": "wanpulse/glpi-plugin",
                                          "BITBUCKET_BRANCH": "feature"}):
            with self.assertRaises(RuntimeError):
                github.validate_checkout()


class ReleaseTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        previous = os.getcwd()
        os.chdir(temp.name)
        self.addCleanup(os.chdir, previous)
        self.sha = "a" * 40
        self.version = "1.2.3"
        Path("dist").mkdir()
        Path("dist/commit.txt").write_text(self.sha)
        Path("CHANGELOG.md").write_text("## 1.2.3\n\nRelease notes\n")
        self.files = [Path("dist/glpi-provconnect-1.2.3.tar.gz"),
                      Path("dist/glpi-provconnect-1.2.3.tar.gz.sha256")]
        for file in self.files:
            file.write_bytes(b"fixture")
        Path("provconnect").mkdir()
        url = f"https://github.com/{github.REPO}/releases/download/1.2.3/{self.files[0].name}"
        Path("provconnect/provconnect.xml").write_text(
            f"<root><versions><version><download_url>{url}</download_url></version></versions></root>")
        for stub in (patch.object(os, "environ", {"RELEASE_VERSION": self.version}),
                     patch.object(github, "current", return_value=self.sha),
                     patch.object(github, "check_package", return_value=(self.version, *self.files))):
            stub.start()
            self.addCleanup(stub.stop)

    @patch.object(github, "request")
    def test_existing_draft_blocks_publication(self, api):
        api.return_value = [{"tag_name": self.version, "draft": True}]
        with self.assertRaisesRegex(RuntimeError, "already exists"):
            github.release("test", self.sha)
        api.assert_called_once_with("test", "/releases?per_page=100&page=1")

    @patch.object(github, "request")
    def test_tag_and_assets_verified_before_publication(self, api):
        asset = {"digest": "sha256:" + hashlib.sha256(b"fixture").hexdigest()}
        api.side_effect = [[], {}, {"id": 123}, asset, asset, {"object": {"sha": self.sha}},
                           {"draft": False, "tag_name": self.version, "html_url": "fixture"}]
        github.release("test", self.sha)
        self.assertEqual(api.call_args_list[1].args[3], {"ref": "refs/tags/1.2.3", "sha": self.sha})
        self.assertTrue(api.call_args_list[2].args[3]["draft"])
        api.assert_called_with("test", "/releases/123", "PATCH", {"draft": False})


if __name__ == "__main__":
    unittest.main()
