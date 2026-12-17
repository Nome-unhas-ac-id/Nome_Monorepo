# Image PHP bersama untuk backend/ dan frontend/my-app (Laravel 13, PHP 8.4: composer.json dan composer.lock sama-sama meminta PHP ^8.4).
# Kode tidak disalin ke image: dipasang lewat volume di docker-compose.yml.
FROM php:8.4-cli

COPY --from=mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/
RUN apt-get update \
 && apt-get install -y --no-install-recommends git unzip curl \
 && rm -rf /var/lib/apt/lists/* \
 && install-php-extensions gd zip intl bcmath pcntl pdo_mysql

# Bawaan PHP hanya 2 MB per unggahan; backend menerima audio sampai 100 MB
# (UploadAudioRequest), jadi batas PHP harus sedikit di atasnya.
RUN printf 'upload_max_filesize=100M\npost_max_size=110M\nmemory_limit=512M\n' \
      > /usr/local/etc/php/conf.d/nome-uploads.ini

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY entrypoint.sh /usr/local/bin/nome-entrypoint
RUN chmod +x /usr/local/bin/nome-entrypoint

WORKDIR /var/www
ENTRYPOINT ["nome-entrypoint"]
