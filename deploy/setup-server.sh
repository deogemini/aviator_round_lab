#!/usr/bin/env bash
# Aviator Round Lab — one-time server provisioning for Ubuntu 22.04 / 24.04 (or Debian 12) with Apache.
#
#   sudo bash deploy/setup-server.sh
#
# Installs (or keeps, if already present): Apache, PHP 8.3 + PHP-FPM, PostgreSQL, Supervisor,
# Certbot for Apache, Composer, git. It does NOT change existing Apache sites, disable modules,
# or enable a firewall. Safe to run again.
set -euo pipefail

if [[ $EUID -ne 0 ]]; then
    echo "Run as root: sudo bash $0" >&2
    exit 1
fi

PHP_VERSION="${PHP_VERSION:-8.3}"
export DEBIAN_FRONTEND=noninteractive

echo "==> Updating package lists"
apt-get update -y

echo "==> Base tools"
apt-get install -y ca-certificates curl git unzip openssl software-properties-common lsb-release

if ! apt-cache show "php${PHP_VERSION}-fpm" >/dev/null 2>&1; then
    echo "==> php${PHP_VERSION} not in default repositories; adding the ondrej/php PPA"
    if [[ "$(lsb_release -is)" == "Ubuntu" ]]; then
        add-apt-repository -y ppa:ondrej/php
        apt-get update -y
    else
        echo "Install PHP ${PHP_VERSION} for $(lsb_release -ds) manually (e.g. packages.sury.org), then re-run." >&2
        exit 1
    fi
fi

echo "==> Apache, PHP ${PHP_VERSION} (FPM), PostgreSQL, Supervisor, Certbot"
apt-get install -y \
    apache2 \
    "php${PHP_VERSION}-fpm" "php${PHP_VERSION}-cli" "php${PHP_VERSION}-pgsql" "php${PHP_VERSION}-bcmath" \
    "php${PHP_VERSION}-mbstring" "php${PHP_VERSION}-xml" "php${PHP_VERSION}-curl" "php${PHP_VERSION}-zip" \
    "php${PHP_VERSION}-intl" \
    postgresql postgresql-contrib \
    supervisor \
    certbot python3-certbot-apache

systemctl enable --now "php${PHP_VERSION}-fpm" postgresql supervisor apache2

if ! command -v composer >/dev/null 2>&1; then
    echo "==> Composer (installer signature verified)"
    tmp="$(mktemp -d)"
    expected="$(curl -fsSL https://composer.github.io/installer.sig)"
    curl -fsSL https://getcomposer.org/installer -o "$tmp/composer-setup.php"
    actual="$(php -r "echo hash_file('sha384', '$tmp/composer-setup.php');")"
    if [[ "$expected" != "$actual" ]]; then
        echo "Composer installer signature mismatch — aborting." >&2
        rm -rf "$tmp"
        exit 1
    fi
    php "$tmp/composer-setup.php" --quiet --install-dir=/usr/local/bin --filename=composer
    rm -rf "$tmp"
fi

apache_version="$(apache2 -v | sed -n 's#^Server version: Apache/\([0-9.]*\).*#\1#p')"
echo
echo "Done."
echo "  PHP:       $(php -r 'echo PHP_VERSION;')"
echo "  Apache:    ${apache_version}  (2.4.47+ needed for WebSocket proxying)"
echo "  Postgres:  $(psql --version | awk '{print $3}')"
echo "  Composer:  $(composer --version 2>/dev/null | awk '{print $3}')"
echo
echo "Next: put the code in /var/www/aviator-round-lab, then run:"
echo "  sudo bash deploy/install.sh <your-domain> <your-email-for-lets-encrypt>"
