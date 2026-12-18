#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../.."
php scripts/testing/prepare-isolated-pgsql.php
exec vendor/bin/phpunit --configuration=phpunit.pgsql.xml "$@"
