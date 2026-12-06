FROM php:8.4-fpm

ARG WWW_UID=1000
ARG WWW_GID=1000

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        git \
        unzip \
        curl \
        libzip-dev \
        libicu-dev \
        libonig-dev \
        default-mysql-client \
    && docker-php-ext-install -j"$(nproc)" \
        pdo_mysql \
        bcmath \
        zip \
        pcntl \
        intl \
        opcache \
    && printf "\n\n\n\n\n\n" | pecl install redis \
    && docker-php-ext-enable redis \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY php.ini /usr/local/etc/php/conf.d/99-custom.ini

RUN groupmod -o -g "${WWW_GID}" www-data \
    && usermod -o -u "${WWW_UID}" -g "${WWW_GID}" www-data \
    && mkdir -p /var/www/backend \
    && chown -R www-data:www-data /var/www

WORKDIR /var/www/backend
