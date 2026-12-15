ARG PHP_VERSION=8.3
FROM php:${PHP_VERSION}-cli-alpine

COPY --from=composer:2 "/usr/bin/composer" "/usr/local/bin/composer"

ENV TZ="Asia/Tokyo"

RUN docker-php-ext-install -j$(nproc) pdo_mysql

WORKDIR "/project"
