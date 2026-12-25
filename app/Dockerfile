FROM dunglas/frankenphp:1.14-php8.4-alpine AS base
RUN install-php-extensions pdo_pgsql pcntl intl opcache
WORKDIR /app

FROM base AS packages
RUN apk add --no-cache unzip
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction

FROM packages AS vendor
COPY . .
RUN composer dump-autoload --no-dev && rm -rf tests

FROM node:24-alpine AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY --from=vendor /app .
RUN npm run build

FROM packages AS test
RUN composer install --no-scripts --no-autoloader --no-interaction
COPY . .
RUN composer dump-autoload
CMD ["composer", "test"]

FROM base
ENV LOG_CHANNEL=stderr
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY --from=vendor /app /app
COPY --from=assets /app/public/build /app/public/build
RUN adduser -D -u 1000 app \
    && chown -R app storage bootstrap/cache /data/caddy /config/caddy
USER app
EXPOSE 8000
CMD ["frankenphp", "php-server", "--root", "/app/public", "--listen", ":8000"]
