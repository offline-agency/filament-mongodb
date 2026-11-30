# Local reproduction of the CI coverage job: PHP CLI with the MongoDB driver and PCOV.
ARG PHP_VERSION=8.5
FROM php:${PHP_VERSION}-cli
RUN apt-get update && apt-get install -y --no-install-recommends git unzip libicu-dev libzip-dev libssl-dev \
    && docker-php-ext-install intl zip \
    && pecl install mongodb pcov \
    && docker-php-ext-enable mongodb pcov \
    && rm -rf /var/lib/apt/lists/* /tmp/pear
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app
