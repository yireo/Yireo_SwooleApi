#!/bin/bash
set -e

# The Swoole PHP extension is required by this module, but not part of the Hersir php-fpm image
php -m | grep -qx swoole && exit 0

apk add --no-cache $PHPIZE_DEPS linux-headers openssl-dev curl-dev brotli-dev
printf "\n\n\n\n\n\n\n\n\n\n" | MAKEFLAGS=-j8 pecl install swoole
docker-php-ext-enable swoole
php -m | grep -qx swoole
