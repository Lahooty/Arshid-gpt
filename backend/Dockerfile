FROM php:8.4-fpm

RUN apt-get update && apt-get install -y --no-install-recommends \
        libpq-dev libmagickwand-dev unzip git \
    && docker-php-ext-install pdo_pgsql pgsql \
    && pecl install redis imagick && docker-php-ext-enable redis imagick \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html
COPY . .

RUN composer install --no-dev --optimize-autoloader --no-scripts || true

EXPOSE 9000
CMD ["php-fpm"]
