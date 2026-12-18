FROM php:8.4-apache-bookworm AS runtime

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev libpng-dev libjpeg-dev libwebp-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install -j2 pdo_pgsql pcntl gd \
    && rm -rf /var/lib/apt/lists/* \
    && a2enmod rewrite \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/mpm_prefork.conf /etc/apache2/mods-available/mpm_prefork.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/portal.ini

WORKDIR /var/www/html

FROM runtime AS build

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
RUN apt-get update && apt-get install -y --no-install-recommends unzip

ARG APP_ENV=production
ENV COMPOSER_ALLOW_SUPERUSER=1
COPY composer.json composer.lock ./
RUN --mount=type=cache,target=/root/.cache/composer \
    if [ "$APP_ENV" != local ] && [ "$APP_ENV" != testing ]; then export COMPOSER_NO_DEV=1; fi \
    && composer install --prefer-dist --no-scripts --no-autoloader --no-progress --no-interaction

COPY . .
RUN if [ "$APP_ENV" != local ] && [ "$APP_ENV" != testing ]; then rm -rf tests phpunit.xml docs; fi \
    && composer dump-autoload --optimize --no-interaction \
    && composer check-platform-reqs

FROM runtime
ARG RELEASE_SHA=local
LABEL org.opencontainers.image.revision=$RELEASE_SHA
COPY --from=build /var/www/html/ ./
RUN chown -R www-data:www-data storage bootstrap/cache
