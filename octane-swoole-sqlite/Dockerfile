# Same stack the experiment was run on: PHP 8.3 + Swoole 6.0.2 + Laravel 12 + Octane 2.
ARG PHP_VERSION=8.3
FROM php:${PHP_VERSION}-cli

ARG SWOOLE_VERSION=6.0.2
ARG LARAVEL_VERSION=^12.0
ARG OCTANE_VERSION=^2.0

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip curl jq procps \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install pcntl

# Swoole from source (default configure options), then enable it.
RUN curl -fsSL "https://github.com/swoole/swoole-src/archive/refs/tags/v${SWOOLE_VERSION}.tar.gz" -o /tmp/swoole.tar.gz \
    && mkdir -p /tmp/swoole && tar -xzf /tmp/swoole.tar.gz -C /tmp/swoole --strip-components=1 \
    && cd /tmp/swoole && phpize && ./configure && make -j"$(nproc)" && make install \
    && docker-php-ext-enable swoole \
    && rm -rf /tmp/swoole /tmp/swoole.tar.gz

# Fresh Laravel app + Octane.
WORKDIR /app
RUN composer create-project --no-interaction --prefer-dist "laravel/laravel:${LARAVEL_VERSION}" . \
    && composer require --no-interaction "laravel/octane:${OCTANE_VERSION}"

# Experiment files + app setup (env, Octane config switch, routes).
COPY experiment/ /app/
COPY docker/setup.sh docker/run-experiments.sh /usr/local/bin/
RUN chmod +x /usr/local/bin/setup.sh /usr/local/bin/run-experiments.sh && setup.sh /app

CMD ["run-experiments.sh"]
