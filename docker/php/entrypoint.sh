#!/bin/sh
# Menyiapkan aplikasi Laravel saat container pertama kali jalan.
# Hanya container dengan NOME_SETUP=1 yang menjalankan langkah ini,
# supaya queue dan scheduler tidak berebut composer install.
set -e

if [ "${NOME_SETUP:-0}" = "1" ]; then
  [ -f vendor/autoload.php ] || composer install --no-interaction --prefer-dist
  if [ ! -f .env ]; then
    cp .env.example .env
    php artisan key:generate --force
  fi
  if grep -q '^DB_CONNECTION=sqlite' .env && [ ! -f database/database.sqlite ]; then
    touch database/database.sqlite
  fi
  php artisan migrate --force
fi

exec "$@"
