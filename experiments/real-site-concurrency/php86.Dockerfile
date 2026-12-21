FROM php:8.6.1-fpm-bookworm@sha256:fe7829b20fac2aa8cf4465eb1f8405f786ed6d597fba7e53040c0c74de3225fd
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev libonig-dev nginx-light \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install pcntl sockets pdo_pgsql pgsql mbstring
