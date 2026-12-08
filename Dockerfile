FROM composer:2 AS composer
FROM php:8.4-cli-alpine
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
WORKDIR /app/backend
COPY backend/composer.* ./
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --prefer-dist --no-scripts
COPY backend/ ./
COPY plan_electronique_advent_of_code_365_jours.json /app/
COPY public/app.css public/app.js ./public/
RUN mkdir -p /var/lib/atelier && chown www-data:www-data /var/lib/atelier && cp docker/crontab /etc/crontabs/www-data && chmod 600 /etc/crontabs/www-data
USER www-data
