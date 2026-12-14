# syntax=docker/dockerfile:1
FROM php:8.3-cli-bookworm

# Helper that installs PHP extensions together with their system dependencies
COPY --from=mlocati/php-extension-installer:2.7 /usr/bin/install-php-extensions /usr/local/bin/
COPY --from=composer:2.8 /usr/bin/composer /usr/local/bin/composer

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip netcat-openbsd \
    && rm -rf /var/lib/apt/lists/* \
    && install-php-extensions intl zip opcache pdo_pgsql mongodb rdkafka

# Exact decimal arithmetic for the Money value object
RUN install-php-extensions bcmath

WORKDIR /app

# Dependencies get their own layer: it is rebuilt (and cached in CI) only when the lock file changes
COPY composer.json composer.lock symfony.lock ./
RUN --mount=type=cache,target=/tmp/composer-cache \
    COMPOSER_CACHE_DIR=/tmp/composer-cache \
    composer install --no-interaction --no-scripts --no-autoloader --prefer-dist

COPY . .
RUN composer dump-autoload --optimize

EXPOSE 8000

HEALTHCHECK --interval=10s --timeout=5s --retries=5 --start-period=10s \
    CMD nc -z localhost 8000 || exit 1

CMD ["php", "-S", "0.0.0.0:8000", "-t", "public"]
