# Image server Aisyah Mart (web admin + kasir) — dipublikasikan ke GitHub Packages (ghcr.io).
# Contoh:  docker run -d -p 8080:80 --env-file .env -v aisyah-storage:/var/www/html/storage ghcr.io/reyhannazera16/aisyah-mart
# Server toko biasa cukup memakai setup.sh; image ini untuk yang lebih suka Docker.

FROM node:22-bookworm-slim AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY . .
RUN npm run build

FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts --no-autoloader --ignore-platform-reqs
COPY . .
RUN composer dump-autoload --optimize --no-dev --no-scripts

FROM php:8.3-apache-bookworm
ADD --chmod=0755 https://github.com/mlocati/docker-php-extension-installer/releases/download/2.7.34/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_mysql mbstring intl gd zip bcmath exif opcache pcntl \
    && apt-get update && apt-get install -y --no-install-recommends mariadb-client cron && rm -rf /var/lib/apt/lists/* \
    && a2enmod rewrite headers \
    && sed -ri 's!/var/www/html!/var/www/html/public!g' /etc/apache2/sites-available/000-default.conf \
    && printf 'upload_max_filesize=25M\npost_max_size=25M\nmemory_limit=256M\n' > /usr/local/etc/php/conf.d/aisyah.ini
WORKDIR /var/www/html
COPY --chown=www-data:www-data . .
COPY --chown=www-data:www-data --from=vendor /app/vendor ./vendor
COPY --chown=www-data:www-data --from=assets /app/public/build ./public/build
COPY --chmod=0755 docker/entrypoint.sh /usr/local/bin/aisyah-entrypoint
ENV APP_ENV=production APP_DEBUG=false LOG_CHANNEL=stderr TRUSTED_PROXIES=*
EXPOSE 80
HEALTHCHECK --interval=30s --timeout=5s CMD curl -fsS http://127.0.0.1/up || exit 1
ENTRYPOINT ["aisyah-entrypoint"]
CMD ["apache2-foreground"]
