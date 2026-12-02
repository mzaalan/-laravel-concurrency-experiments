ARG PHP_VERSION=8.6
FROM php:${PHP_VERSION}-cli
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
RUN apt-get update && apt-get install -y --no-install-recommends git unzip libsqlite3-dev libonig-dev \
    && docker-php-ext-install pdo_sqlite mbstring \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /app
ENV COMPOSER_ALLOW_SUPERUSER=1
COPY composer.* ./
RUN composer install --no-interaction --prefer-dist --no-progress
COPY transaction-scenario-test.php ./
CMD ["composer", "test"]
