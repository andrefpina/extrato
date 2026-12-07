# Stage 1: build the PHAR from the production dependencies only.
FROM php:8.4-cli-alpine AS build

RUN apk add --no-cache icu-dev unzip \
    && docker-php-ext-install intl

COPY --from=composer:2.11 /usr/bin/composer /usr/bin/composer

ENV COMPOSER_ALLOW_SUPERUSER=1

WORKDIR /src

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-autoloader

COPY . .
RUN composer dump-autoload --no-dev --optimize

ARG VERSION
RUN php extrato app:build extrato --build-version="${VERSION:-dev}"

# Stage 2: the PHAR, PHP with intl, and a user that isn't root.
FROM php:8.4-cli-alpine

LABEL org.opencontainers.image.source="https://github.com/andrefpina/extrato" \
      org.opencontainers.image.description="Export card movements from Portuguese providers as JSON, CSV, TSV or Markdown."

# icu-data-full has every locale's data, so --locale pt-PT works; Alpine's
# default icu-data-en has English only.
RUN apk add --no-cache icu-libs icu-data-full \
    && apk add --no-cache --virtual .intl-build-deps icu-dev \
    && docker-php-ext-install intl \
    && apk del .intl-build-deps \
    && addgroup -g 10001 extrato \
    && adduser -D -u 10001 -G extrato extrato

COPY --from=build /src/builds/extrato /usr/local/bin/extrato

USER extrato

ENTRYPOINT ["extrato"]
