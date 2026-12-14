#!/usr/bin/env bash
set -euo pipefail

apt-get update -qq
apt-get install -y --no-install-recommends git python3

php tools/build-release.php
(
    cd dist
    sha256sum --check glpi-provconnect-*.tar.gz.sha256
)
python3 ci/check_package.py
git rev-parse HEAD > dist/commit.txt
