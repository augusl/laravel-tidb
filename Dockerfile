ARG PHP_VERSION=8.3
FROM php:${PHP_VERSION}-cli-alpine

COPY --from=composer:latest "/usr/bin/composer" "/usr/local/bin/composer"

ENV TZ="Asia/Tokyo"

RUN docker-php-ext-install -j$(nproc) "pdo" "pdo_mysql"

COPY ./ "/project"

WORKDIR "/project"
