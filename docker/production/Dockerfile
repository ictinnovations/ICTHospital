# Production image for ICTHospital: Laravel 12 on PHP 8.3 with Apache.
# Self-contained apart from the database. See docker/production/compose.yml for a ready setup
# with MariaDB, and the README "Docker" section for the run options.
#
# Copyright (c) ICT Innovations <https://www.ictinnovations.com>
# Part of ICTHospital <https://www.icthospital.com>
# Licensed under the GNU General Public License v3.0.

# Composer packages are installed in their own stage, so the final image carries no Composer,
# git or dev dependencies.
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-progress \
        --no-scripts --no-autoloader --ignore-platform-reqs
COPY . .
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative --no-scripts

FROM php:8.3-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
        libzip-dev libpng-dev libjpeg-dev libfreetype6-dev libonig-dev libxml2-dev libicu-dev \
    && docker-php-ext-configure gd --with-jpeg --with-freetype \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql mbstring zip gd bcmath intl exif opcache \
    && rm -rf /var/lib/apt/lists/* \
    && a2enmod rewrite headers \
    && sed -ri 's!/var/www/html!/var/www/html/public!g' /etc/apache2/sites-available/000-default.conf \
    && printf '<Directory /var/www/html/public>\n    AllowOverride All\n</Directory>\nServerName localhost\nServerTokens Prod\nServerSignature Off\n' \
        > /etc/apache2/conf-enabled/icthospital.conf \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf 'upload_max_filesize=20M\npost_max_size=25M\nmemory_limit=256M\nexpose_php=Off\nopcache.validate_timestamps=0\n' \
        > "$PHP_INI_DIR/conf.d/icthospital.ini"

WORKDIR /var/www/html
COPY --from=vendor --chown=www-data:www-data /app /var/www/html
COPY docker/production/entrypoint.sh /usr/local/bin/icthospital-entrypoint
RUN chmod +x /usr/local/bin/icthospital-entrypoint \
    && rm -rf .git tests docker/production/compose.yml bootstrap/cache/*.php \
    && cp -a storage /opt/icthospital-storage-skeleton

# Uploads, logs, the generated app key and the Passport keys all live here.
VOLUME /var/www/html/storage

ENV APP_ENV=production \
    APP_DEBUG=false \
    APP_URL=http://localhost:8080 \
    DB_CONNECTION=mysql \
    DB_HOST=db \
    DB_PORT=3306 \
    DB_DATABASE=icthospital \
    DB_USERNAME=icthospital \
    LOG_CHANNEL=stderr

EXPOSE 80
HEALTHCHECK --interval=30s --timeout=5s --start-period=90s --retries=3 \
    CMD php -r 'exit(@file_get_contents("http://127.0.0.1/") === false ? 1 : 0);'

ENTRYPOINT ["icthospital-entrypoint"]
CMD ["apache2-foreground"]
