#!/bin/sh
# Container healthcheck of the web role: /up through nginx and php-fpm, with
# the host name of APP_URL (Laravel rejects host names it does not trust).
# The worker and scheduler services override it in the compose file.
set -eu
host="${APP_URL:-http://localhost}"
host="${host#*://}"
host="${host%%/*}"
exec curl --fail --silent --show-error --max-time 4 \
    --header "Host: $host" \
    --output /dev/null http://127.0.0.1:8080/up
