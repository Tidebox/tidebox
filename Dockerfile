# syntax=docker/dockerfile:1.7
#
# Tidebox application image.
#
# One image, three roles chosen by the command (docker/scripts/entrypoint.sh):
#   web        nginx + php-fpm on :8080 (the default)
#   worker     php artisan queue:work (queues default,thumbs)
#   scheduler  php artisan schedule:work
# Any other command runs as given (php artisan migrate --force, a shell...).
#
# Stages:
#   php-base  PHP 8.3 FPM (Alpine) with the extensions the app needs
#   vendor    composer install --no-dev, optimized autoloader, package discovery
#   assets    npm ci, vite build (wayfinder needs PHP, so it runs on php-base),
#             then vue-tsc (types:check): a type error fails the image build
#   runtime   php-base + nginx, ffmpeg, poppler-utils, pg client; the code is
#             root-owned and read-only, the app runs as uid 1000 ("tidebox")
#
# Build (BuildKit): docker build -t tidebox:dev .
# Platforms: linux/amd64 and linux/arm64 (the release builds both, each on a
# native runner). Every base image is multi-arch and nothing is downloaded
# per architecture: the Alpine packages, the PHP extensions (compiled) and the
# npm native bindings (package-lock.json lists both linux-x64-musl and
# linux-arm64-musl) follow the build platform. Another platform on a machine
# with QEMU: docker buildx build --platform linux/arm64 -t tidebox:arm64 --load .

ARG PHP_VERSION=8.3
ARG NODE_VERSION=24

# ---------------------------------------------------------------------------
FROM node:${NODE_VERSION}-alpine AS node

# ---------------------------------------------------------------------------
FROM php:${PHP_VERSION}-fpm-alpine AS php-base

# install-php-extensions pulls the build dependencies, compiles, keeps only
# the runtime libraries and cleans up after itself.
COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions exif ftp gd intl pcntl pdo_pgsql zip \
    && rm /usr/local/bin/install-php-extensions

# ---------------------------------------------------------------------------
FROM php-base AS vendor

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1
WORKDIR /app

# Dependencies first: this layer is reused until composer.lock changes.
COPY composer.json composer.lock ./
RUN --mount=type=cache,target=/root/.composer/cache \
    composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-progress

COPY . .
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative \
    && composer check-platform-reqs --no-dev \
    && php artisan package:discover --ansi

# ---------------------------------------------------------------------------
FROM php-base AS assets

COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN apk add --no-cache libstdc++ \
    && ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx

# Caps the V8 heap of npm, Vite and vue-tsc: the DEV host has a few GB of
# RAM to spare and runs other services.
ARG NODE_MAX_OLD_SPACE_SIZE=1536
ENV NODE_OPTIONS=--max-old-space-size=${NODE_MAX_OLD_SPACE_SIZE}

WORKDIR /app
COPY package.json package-lock.json ./
RUN --mount=type=cache,target=/root/.npm \
    npm ci --no-audit --no-fund

# The code with its production vendor/ (the wayfinder vite plugin runs
# php artisan wayfinder:generate, which boots the application).
COPY --from=vendor /app /app
RUN npm run build && npm run types:check

# ---------------------------------------------------------------------------
FROM php-base AS runtime

ARG UID=1000
ARG GID=1000

# nginx: the HTTP front of the web role. ffmpeg/ffprobe: video thumbnails and
# media metadata. poppler-utils (pdftoppm): PDF thumbnails. postgresql17-client:
# pg_dump for cloudspace:backup. tini: PID 1, reaps ffmpeg children.
# restic and the ssh client: backups made by Tidebox (docs/plan/backups.md).
RUN apk add --no-cache nginx ffmpeg poppler-utils postgresql17-client tini curl \
        restic openssh-client-default openssh-keygen \
    && addgroup -g "${GID}" tidebox \
    && adduser -u "${UID}" -G tidebox -h /var/www -s /sbin/nologin -D tidebox \
    && rm -f /usr/local/etc/php-fpm.d/* /etc/nginx/http.d/default.conf \
    && mkdir -p /var/lib/nginx/tmp /var/log/nginx /run/nginx \
    && chown -R tidebox:tidebox /var/lib/nginx /var/log/nginx /run/nginx

COPY docker/php/tidebox.ini /usr/local/etc/php/conf.d/zz-tidebox.ini
COPY docker/php/fpm-pool.conf /usr/local/etc/php-fpm.d/zz-tidebox.conf
COPY docker/nginx/nginx.conf /etc/nginx/nginx.conf
COPY --chmod=755 docker/scripts/entrypoint.sh /usr/local/bin/tidebox-entrypoint
COPY --chmod=755 docker/scripts/healthcheck.sh /usr/local/bin/tidebox-healthcheck

WORKDIR /var/www/html

# Code and dependencies stay owned by root: the application can write only
# storage/ (a volume) and bootstrap/cache (the caches built at start).
COPY --from=vendor /app /var/www/html
COPY --from=assets /app/public/build /var/www/html/public/build
RUN chown tidebox:tidebox bootstrap/cache \
    && chown -R tidebox:tidebox storage

# Compiled Blade views stay inside the container, never on the shared
# storage volume: a new image must never pick up the views of the old one.
# The scheduler container takes the nightly database dump (a Docker host
# has no root crontab running deploy/backup-cloudspace.sh) and new Android
# app releases from the public feed (nobody runs tidebox:app-release here).
# .env can turn either off: TIDEBOX_BACKUP_SCHEDULE=false,
# TIDEBOX_APP_RELEASES_FEED= (empty).
ENV VIEW_COMPILED_PATH=/tmp/views \
    TMPDIR=/var/www/html/storage/tmp/php \
    LOG_CHANNEL=stderr \
    TIDEBOX_BACKUP_SCHEDULE=true \
    TIDEBOX_BACKUP_DISK_MOUNT=/backup-disk \
    TIDEBOX_DOCKER=true \
    TIDEBOX_APP_RELEASES_FEED=https://tidebox.dev/android/dev.tidebox.app/latest.json

ARG GIT_SHA=unknown
LABEL org.opencontainers.image.title="tidebox" \
      org.opencontainers.image.revision="${GIT_SHA}" \
      org.opencontainers.image.source="https://github.com/tidebox/tidebox"
ENV TIDEBOX_REVISION=${GIT_SHA}

USER tidebox
EXPOSE 8080

HEALTHCHECK --interval=30s --timeout=5s --start-period=40s --retries=3 \
    CMD ["tidebox-healthcheck"]

ENTRYPOINT ["/sbin/tini", "--", "tidebox-entrypoint"]
CMD ["web"]
