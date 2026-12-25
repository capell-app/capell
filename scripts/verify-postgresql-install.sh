#!/usr/bin/env bash

# Installs Capell Core, Admin and Frontend from this checkout into a fresh
# Laravel host on PostgreSQL, then opens every admin screen, publishes a page
# and reads it as a visitor.
#
# The test suites build their schema from migrations and never run the
# installer, so none of them can observe a real PostgreSQL site.
#
# The database must exist and be empty. Its address comes from DB_HOST, DB_PORT,
# DB_DATABASE, DB_USERNAME and DB_PASSWORD. Requires network access for Composer:
#   DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=capell_install DB_USERNAME=postgres \
#   DB_PASSWORD=secret bash scripts/verify-postgresql-install.sh

set -euo pipefail

: "${DB_HOST:?Set DB_HOST to the PostgreSQL server}"
: "${DB_PORT:?Set DB_PORT to the PostgreSQL port}"
: "${DB_DATABASE:?Set DB_DATABASE to an empty database}"
: "${DB_USERNAME:?Set DB_USERNAME}"
: "${DB_PASSWORD:?Set DB_PASSWORD}"

repository_root="${CAPELL_CHECKOUT:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"
consumer_root="$(mktemp -d "${TMPDIR:-/tmp}/capell-postgresql-install.XXXXXX")"
admin_email="admin@example.test"

trap 'rm -rf "${consumer_root}"' EXIT

# The skeleton's own scripts create and migrate an SQLite file; Capell's installer migrates here.
composer create-project --no-interaction --no-progress --prefer-dist --no-scripts laravel/laravel "${consumer_root}/host"
cd "${consumer_root}/host"
cp .env.example .env

export DB_CONNECTION=pgsql DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD
export APP_URL=http://postgresql-install.test

composer config minimum-stability dev
composer config prefer-stable true

for package in core admin frontend; do
    composer config "repositories.capell-${package}" --json \
        "{\"type\":\"path\",\"url\":\"${repository_root}/packages/${package}\",\"options\":{\"symlink\":false,\"versions\":{\"capell-app/${package}\":\"1.x-dev\"}}}"
done

composer require --no-interaction --no-progress --with-all-dependencies \
    capell-app/core:@dev capell-app/admin:@dev capell-app/frontend:@dev
php artisan key:generate --no-interaction
# --theme=none keeps the check to the packages in this repository.
php artisan capell:install --no-interaction --packages=capell-app/admin,capell-app/frontend --theme=none \
    --url="${APP_URL}" --admin-email="${admin_email}"

cp "${repository_root}/scripts/postgresql-install/PostgresqlInstallTest.php.stub" \
    tests/Feature/PostgresqlInstallTest.php

# The variables above win over the SQLite settings in the host's phpunit.xml, which does not force them.
CAPELL_POSTGRESQL_INSTALL_EMAIL="${admin_email}" \
    php vendor/bin/phpunit --do-not-cache-result --configuration=phpunit.xml --fail-on-risky \
        tests/Feature/PostgresqlInstallTest.php

printf 'PostgreSQL install verified\n'
