FROM dunglas/frankenphp:1.14-php8.4-alpine AS base
RUN install-php-extensions pdo_pgsql pcntl intl opcache
WORKDIR /app

FROM base AS vendor
RUN apk add --no-cache unzip
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction
COPY . .
RUN composer dump-autoload --optimize --no-dev && php artisan package:discover && rm -rf tests

FROM vendor AS test
COPY . .
RUN composer install --no-interaction
CMD ["sh", "-c", "vendor/bin/pint --test && vendor/bin/phpstan analyse --memory-limit=1G --no-progress && vendor/bin/phpunit"]

FROM base
ENV SERVER_NAME=:8000 LOG_CHANNEL=stderr
COPY --from=vendor /app /app
RUN adduser -D -u 1000 app \
    && chown -R app storage bootstrap/cache /data/caddy /config/caddy
USER app
EXPOSE 8000
CMD ["frankenphp", "php-server", "--root", "/app/public", "--listen", ":8000"]
