FROM composer:2 AS composer
FROM php:8.4-cli-bookworm
RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev unzip \
    && docker-php-ext-install pdo_pgsql \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer validate --no-check-publish && composer install --no-dev --no-scripts --no-plugins --no-interaction --prefer-dist
COPY . .
RUN composer dump-autoload --no-dev --classmap-authoritative --no-scripts \
    && find src public tests -name '*.php' -print0 | xargs -0 -n1 php -l \
    && php -l bin/console && php tests/billing.php && php tests/boundaries.php
ENV PHP_CLI_SERVER_WORKERS=4
EXPOSE 8080
CMD ["php","-d","display_errors=0","-S","0.0.0.0:8080","-t","public","public/index.php"]
