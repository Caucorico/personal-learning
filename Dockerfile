FROM node:24-alpine AS frontend
WORKDIR /frontend
COPY frontend/package*.json ./
RUN npm ci
COPY frontend/ ./
RUN npm run build

FROM composer:2 AS composer
FROM php:8.4-cli-alpine
RUN apk add --no-cache libpq \
    && apk add --no-cache --virtual .pgsql-build-deps $PHPIZE_DEPS libpq-dev \
    && docker-php-ext-install pdo_pgsql pcntl \
    && apk del .pgsql-build-deps
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
WORKDIR /app/backend
COPY backend/composer.* ./
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-interaction --prefer-dist --no-scripts
COPY backend/ ./
COPY plan_electronique_advent_of_code_365_jours.json /app/
COPY --from=frontend /frontend/dist/ ./public/
RUN mkdir -p var /var/lib/atelier \
    && chown www-data:www-data var /var/lib/atelier \
    && cp docker/crontab /etc/crontabs/www-data \
    && chmod 600 /etc/crontabs/www-data
USER www-data
