FROM php:8.3-fpm-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        git \
        unzip \
        libicu-dev \
        libsqlite3-dev \
        libcurl4-openssl-dev \
        libzip-dev \
    && docker-php-ext-install -j"$(nproc)" pdo_sqlite intl zip curl \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

COPY composer.json composer.lock ./
RUN composer install --no-interaction --no-progress --prefer-dist --no-scripts

COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-digestbot.ini
COPY . .

RUN mkdir -p /app/data/db /app/data/locks /app/data/logs /app/data/answers /app/data/catalogs \
    && chown -R www-data:www-data /app

USER www-data

EXPOSE 9000

CMD ["php-fpm"]
