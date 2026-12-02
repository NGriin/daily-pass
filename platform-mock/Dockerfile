FROM php:8.4-cli-bookworm

# Official CLI images usually include PDO SQLite. Build it if the base omits it.
RUN if ! php -r 'exit(extension_loaded("pdo_sqlite") ? 0 : 1);'; then \
        apt-get update && apt-get install -y --no-install-recommends libsqlite3-dev \
        && docker-php-ext-install pdo_sqlite && rm -rf /var/lib/apt/lists/*; \
    fi \
    && mkdir -p /data

WORKDIR /mock
COPY . .
ENV PHP_CLI_SERVER_WORKERS=4
EXPOSE 8080
CMD ["sh", "-ec", "php migrate.php && exec php -d display_errors=0 -S 0.0.0.0:8080 -t public public/index.php"]
