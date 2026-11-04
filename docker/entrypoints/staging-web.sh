#!/bin/sh
set -eu

php artisan optimize:clear >/dev/null
php-fpm -D

exec nginx -g "daemon off;"
