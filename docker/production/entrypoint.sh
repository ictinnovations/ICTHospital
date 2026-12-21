#!/bin/sh
# Start-up for the ICTHospital production image (docker/production/Dockerfile).
#
# Every start: writes .env from the container environment, waits for the database, runs the
# migrations and the seeder (both safe to repeat), then starts Apache. The first start also
# creates the app key and the Passport keys and keeps them in the storage volume, so sessions
# and API tokens survive a container rebuild.
#
# Copyright (c) ICT Innovations <https://www.ictinnovations.com>
# Part of ICTHospital <https://www.icthospital.com>
# Licensed under the GNU General Public License v3.0.
set -e
cd /var/www/html

# An empty named volume hides the image's storage folders, so put the skeleton back first.
cp -an /opt/icthospital-storage-skeleton/. storage/
mkdir -p storage/app/public storage/framework/cache/data storage/framework/sessions \
         storage/framework/views storage/logs
chown -R www-data:www-data storage bootstrap/cache

# Without APP_KEY in the environment, generate one once and keep it in the volume.
if [ -z "$APP_KEY" ]; then
  if [ ! -s storage/app/.app_key ]; then
    php -r 'echo "base64:".base64_encode(random_bytes(32));' > storage/app/.app_key
    chmod 600 storage/app/.app_key
    chown www-data:www-data storage/app/.app_key
    echo "icthospital: generated a new app key in storage/app/.app_key"
  fi
  APP_KEY=$(cat storage/app/.app_key)
  export APP_KEY
fi

# Apache does not hand the container environment to PHP reliably, so write it to .env.
# Single-quoted values are taken literally by the dotenv parser. A value that itself holds a
# single quote goes in double quotes instead, with backslashes, quotes and $ escaped.
env_line() {
  eval "v=\${$1-}"
  case "$v" in
    *\'*) printf '%s="%s"\n' "$1" "$(printf '%s' "$v" | sed -e 's/\\/\\\\/g' -e 's/"/\\"/g' -e 's/\$/\\$/g')" ;;
    *) printf "%s='%s'\n" "$1" "$v" ;;
  esac
}
: "${DB_PASSWORD:=icthospital}"
: "${SESSION_DRIVER:=database}"
: "${CACHE_STORE:=database}"
: "${QUEUE_CONNECTION:=database}"
: "${LARAVEL_LOGGER_USER_MODEL:=App\\Models\\User}"
export DB_PASSWORD SESSION_DRIVER CACHE_STORE QUEUE_CONNECTION LARAVEL_LOGGER_USER_MODEL
{
  for name in $(env | sed -n 's/^\(\(APP\|DB\|MAIL\|LOG\|SESSION\|CACHE\|QUEUE\|FILESYSTEM\|BCRYPT\|CRON\|LARAVEL\)_[A-Z0-9_]*\)=.*/\1/p' | sort -u); do
    env_line "$name"
  done
} > .env
chown www-data:www-data .env
chmod 640 .env

echo "icthospital: waiting for the database at $DB_HOST:$DB_PORT"
i=0
until php -r 'new PDO("mysql:host=".getenv("DB_HOST").";port=".getenv("DB_PORT").";dbname=".getenv("DB_DATABASE"), getenv("DB_USERNAME"), getenv("DB_PASSWORD"));' 2>/dev/null; do
  i=$((i + 1))
  if [ "$i" -ge 60 ]; then
    echo "icthospital: database not reachable after 120s, giving up" >&2
    exit 1
  fi
  sleep 2
done

as_www() { su -s /bin/sh www-data -c "$*"; }

as_www "php artisan package:discover --ansi" >/dev/null
as_www "php artisan migrate --force"
as_www "php artisan db:seed --force"
as_www "php artisan hospital:sync-permissions" || true

if [ ! -s storage/oauth-private.key ]; then
  as_www "php artisan passport:keys --force"
fi

[ -L public/storage ] || as_www "php artisan storage:link" || true
as_www "php artisan config:cache"
as_www "php artisan route:cache" || echo "icthospital: route cache skipped"
as_www "php artisan view:cache"

# Scheduled tasks (reminders). Set ICTHOSPITAL_SCHEDULER=0 when an outside cron runs them.
if [ "${ICTHOSPITAL_SCHEDULER:-1}" = "1" ]; then
  ( while true; do as_www "php artisan schedule:run" >/dev/null 2>&1 || true; sleep 60; done ) &
fi

echo "icthospital: ready on $APP_URL"
exec "$@"
