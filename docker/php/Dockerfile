# Image PHP bersama untuk backend/ dan frontend/my-app (Laravel 13, PHP 8.4: composer.json dan composer.lock sama-sama meminta PHP ^8.4).
# Kode tidak disalin ke image: dipasang lewat volume di docker-compose.yml.
FROM php:8.4-cli

COPY --from=mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/
RUN apt-get update \
 && apt-get install -y --no-install-recommends git unzip curl \
 && rm -rf /var/lib/apt/lists/* \
 && install-php-extensions gd zip intl bcmath pcntl pdo_mysql

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY entrypoint.sh /usr/local/bin/nome-entrypoint
RUN chmod +x /usr/local/bin/nome-entrypoint

WORKDIR /var/www
ENTRYPOINT ["nome-entrypoint"]
