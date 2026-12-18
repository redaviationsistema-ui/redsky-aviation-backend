#!/bin/sh
set -eu

if [ "$#" -eq 0 ]; then
    echo "Usage: INTEGRATION_API_BASE_URL=http://127.0.0.1:8000/api/v1 run-charter-integration.sh vendor/bin/phpunit [args...]" >&2
    exit 64
fi
case "$1" in
    vendor/bin/phpunit|./vendor/bin/phpunit|*/vendor/bin/phpunit|phpunit) ;;
    *) echo "Blocked: this guarded runner accepts PHPUnit only; external service simulators belong in the tests." >&2; exit 78 ;;
esac

: "${INTEGRATION_API_BASE_URL:?Set an explicit local API URL; no production fallback is allowed.}"
CHARTER_INTEGRATION_STRIPE=mock \
CHARTER_INTEGRATION_DOCUSIGN=mock \
php "$(dirname "$0")/guard-charter-integration.php"
exec "$@"
