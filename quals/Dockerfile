# PHP for the qual environment's web server and qual runner (see compose.yml)
ARG PHP_VERSION
FROM php:${PHP_VERSION}-cli
RUN docker-php-ext-install pdo_mysql
