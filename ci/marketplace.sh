#!/usr/bin/env bash
set -euo pipefail

if ! command -v pwsh >/dev/null; then
    . /etc/os-release
    curl -fsSLo /tmp/microsoft.deb "https://packages.microsoft.com/config/$ID/$VERSION_ID/packages-microsoft-prod.deb"
    dpkg -i /tmp/microsoft.deb
    apt-get update -qq
    apt-get install -y --no-install-recommends powershell
fi
if ! docker compose version >/dev/null 2>&1; then
    # Keep the daemon and CLI supplied by Pipelines, install only the Compose plugin.
    (
        cd /tmp
        apt-get update -qq
        apt-get download docker-compose-v2
        dpkg-deb -x docker-compose-v2_*.deb /tmp/compose
        install -D -m 755 "$(find /tmp/compose/usr -name docker-compose -type f -print -quit)" \
            /usr/local/lib/docker/cli-plugins/docker-compose
    )
fi
docker compose version
trap 'docker compose -f tests/compose.yml down -v' EXIT
docker compose -f tests/compose.yml up -d --quiet-pull
pwsh -NoProfile -File tests/run-matrix.ps1
