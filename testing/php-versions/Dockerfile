# An image for testing the package on a specific version of PHP. Used by testing/run-all-php-versions.sh and
# testing/run-all-database-versions.sh.
# Build with e.g.: docker build --build-arg PHP_VERSION=8.2 --tag mysql-session-handler-php8.2-test testing/php-versions
ARG PHP_VERSION=8.2
FROM php:${PHP_VERSION}-cli

# The mysqli extension, which the package needs, isn't enabled in the official images, so it's built.
RUN docker-php-ext-install mysqli > /dev/null
