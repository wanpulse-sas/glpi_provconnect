#!/usr/bin/env bash
set -euo pipefail

find provconnect -name '*.php' -print0 | xargs -0 -n1 php -l
if [[ "$GLPI_PROFILE" == legacy ]]; then
    exit 0
fi

apt-get update -qq
apt-get install -y --no-install-recommends git unzip python3 libzip-dev
docker-php-ext-install zip
curl -fsSLo /tmp/composer-setup.php https://getcomposer.org/installer
signature=$(curl -fsSL https://composer.github.io/installer.sig)
printf '%s  /tmp/composer-setup.php\n' "$signature" | sha384sum -c -
php /tmp/composer-setup.php --2 --install-dir=/usr/local/bin --filename=composer
composer install --no-interaction --no-progress --no-plugins
composer --no-plugins validate --strict
composer --no-plugins audit --locked
composer --no-plugins run-script lint
for test in connection matcher association deviceview webhook; do
    php "tests/${test}_test.php"
done
python3 tools/update-locales.py
git diff --exit-code -- provconnect/locales
