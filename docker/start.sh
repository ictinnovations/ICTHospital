#!/bin/sh
# Start command of the app service in docker-compose.yml. On a fresh clone it creates .env pointed at
# the db service, installs the Composer packages and generates the app key; later starts skip all three.
# The database settings go into .env, not the container environment, because artisan serve does not
# pass DB_* variables on to the processes that serve the pages.
set -e
cd /app

if [ ! -f .env ]; then
  cp .env.example .env
  sed -i \
    -e 's|^APP_URL=.*|APP_URL=http://localhost:8082|' \
    -e 's|^DB_CONNECTION=.*|DB_CONNECTION=mysql|' \
    -e 's|^# DB_HOST=.*|DB_HOST=db|' \
    -e 's|^# DB_PORT=.*|DB_PORT=3306|' \
    -e 's|^# DB_DATABASE=.*|DB_DATABASE=icthospital|' \
    -e 's|^# DB_USERNAME=.*|DB_USERNAME=icthospital|' \
    -e 's|^# DB_PASSWORD=.*|DB_PASSWORD=icthospital|' \
    .env
fi

[ -f vendor/autoload.php ] || composer install --no-interaction --prefer-dist

grep -q '^APP_KEY=base64:' .env || php artisan key:generate --force

exec php artisan serve --host=0.0.0.0 --port=8000
