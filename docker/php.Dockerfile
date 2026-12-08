# Local reproduction of the CI test and coverage jobs: PHP CLI with the MongoDB driver and PCOV.
ARG PHP_VERSION=8.5
FROM php:${PHP_VERSION}-cli
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
# PHP 8.6 images no longer ship PEAR's pecl: install the driver with PIE there. PCOV does not build on 8.6 yet,
# so the 8.6 image runs the tests and coverage stays on 8.5, as in CI.
COPY --from=ghcr.io/php/pie:bin /pie /usr/bin/pie
RUN apt-get update && apt-get install -y --no-install-recommends git unzip libicu-dev libzip-dev libssl-dev libonig-dev \
    && docker-php-ext-install intl zip $(php -m | grep -qx mbstring || echo mbstring) \
    && if command -v pecl >/dev/null; then \
         pecl install mongodb pcov && docker-php-ext-enable mongodb pcov; \
       else \
         pie install mongodb/mongodb-extension; \
       fi \
    && rm -rf /var/lib/apt/lists/* /tmp/pear
WORKDIR /app
