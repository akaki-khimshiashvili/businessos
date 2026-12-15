# syntax=docker/dockerfile:1
#
# Production image for BusinessOS. One image runs every PHP role (web, queue, scheduler, realtime); a second, tiny
# image (target "web") is Caddy with the built public/ folder. Built by compose.prod.yaml.

# ---- 1. Front-end assets (Vite). VITE_* values are baked into the JavaScript, so they are build arguments. ----
FROM node:22-alpine AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY vite.config.ts tsconfig.json ./
COPY resources resources
COPY public public
ARG VITE_APP_NAME=BusinessOS
ARG VITE_REVERB_APP_KEY
ARG VITE_REVERB_HOST
ARG VITE_REVERB_PORT=443
ARG VITE_REVERB_SCHEME=https
RUN npm run build

# ---- 2. PHP dependencies (no dev packages) ----
FROM php:8.5-cli-bookworm AS vendor
COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
RUN apt-get update && apt-get install -y --no-install-recommends git unzip \
    && rm -rf /var/lib/apt/lists/* \
    && install-php-extensions pdo_pgsql pgsql redis intl zip bcmath gd sodium pcntl
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction

# ---- 3. The application ----
FROM php:8.5-fpm-bookworm AS app
COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
# ffmpeg: videos buyers send are checked frame by frame for the product.
RUN apt-get update && apt-get install -y --no-install-recommends ffmpeg unzip \
    && rm -rf /var/lib/apt/lists/* \
    && install-php-extensions pdo_pgsql pgsql redis intl zip bcmath gd sodium pcntl opcache
COPY docker/prod/php.ini /usr/local/etc/php/conf.d/zz-production.ini
COPY docker/prod/www.conf /usr/local/etc/php-fpm.d/zz-production.conf

WORKDIR /var/www/html
COPY --from=vendor /app/vendor vendor
COPY . .
COPY --from=assets /app/public/build public/build
RUN composer dump-autoload --optimize --classmap-authoritative --no-dev --no-interaction \
    && mkdir -p storage/app/public storage/app/private storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache

COPY docker/prod/entrypoint.sh /usr/local/bin/entrypoint
RUN chmod +x /usr/local/bin/entrypoint
ENTRYPOINT ["entrypoint"]
CMD ["php-fpm"]

# ---- 4. Caddy: HTTPS, compression, static files, and the hand-off to PHP and the realtime server ----
FROM caddy:2-alpine AS web
COPY docker/prod/Caddyfile /etc/caddy/Caddyfile
COPY --from=app /var/www/html/public /srv/public
