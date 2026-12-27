#!/bin/sh
# Tidebox container entrypoint (runs under tini, as the "tidebox" user).
#
#   web        php-fpm + nginx on :8080 (default)
#   worker     queue worker for the default and thumbs queues
#   scheduler  schedule:work
#   anything else is executed as given (php artisan migrate --force, sh...)
#
# The roles prepare the storage volume and build the Laravel caches
# (config, routes, events, views) from the container environment before
# starting, so a new image or a changed env file takes effect on restart.
set -eu

APP_DIR=/var/www/html
STORAGE="$APP_DIR/storage"

prepare_storage() {
    # The storage volume may be empty (first start) or come from an older
    # image: create every directory the application and nginx expect.
    for dir in \
        app/private app/public \
        framework/cache/data framework/sessions framework/testing \
        logs blobs tmp/php tmp/uploads tmp/nginx-body
    do
        mkdir -p "$STORAGE/$dir"
    done
    mkdir -p "${VIEW_COMPILED_PATH:-/tmp/views}"

    if [ ! -w "$STORAGE" ]; then
        echo "entrypoint: $STORAGE is not writable by uid $(id -u)" >&2
        exit 1
    fi
}

build_caches() {
    php "$APP_DIR/artisan" optimize --no-interaction
}

role="${1:-web}"

case "$role" in
    web)
        prepare_storage
        build_caches

        php-fpm --nodaemonize &
        fpm=$!
        nginx -g 'daemon off;' &
        web=$!

        # Forward stop signals to both; leave as soon as either one dies so
        # Docker restarts the container (restart: unless-stopped).
        trap 'kill -TERM "$fpm" "$web" 2>/dev/null' TERM INT QUIT
        while kill -0 "$fpm" 2>/dev/null && kill -0 "$web" 2>/dev/null; do
            sleep 2 &
            wait $! 2>/dev/null || true
        done
        kill -TERM "$fpm" "$web" 2>/dev/null || true
        wait "$fpm" 2>/dev/null || true
        wait "$web" 2>/dev/null || true
        exit 1
        ;;
    worker)
        prepare_storage
        build_caches
        shift
        # --max-time: the worker exits every hour and Docker starts it again
        # (memory hygiene); --memory below the container limit.
        # TIDEBOX_QUEUE_CONNECTION=backup in the backup service, which
        # takes only the backup jobs (config/queue.php).
        exec php "$APP_DIR/artisan" queue:work "${TIDEBOX_QUEUE_CONNECTION:-database}" \
            --queue="${TIDEBOX_QUEUES:-default,thumbs}" \
            --tries=1 --max-time=3600 --memory="${TIDEBOX_WORKER_MEMORY:-128}" \
            --sleep=3 "$@"
        ;;
    scheduler)
        prepare_storage
        build_caches
        exec php "$APP_DIR/artisan" schedule:work
        ;;
    *)
        exec "$@"
        ;;
esac
