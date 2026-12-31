#!/bin/sh
# Runs before every PHP role: cache config, routes, views and events for this container, then start the command.
# Everything runs as www-data, so a hole in the app or a package is not root in the container. Only php-fpm's master
# starts as root; it runs the site itself as www-data.
set -e
cd /var/www/html

as_app=""
if [ "$(id -u)" = "0" ]; then
    as_app="setpriv --reuid=www-data --regid=www-data --init-groups"
    # Files written by earlier versions of this script belong to root. A file deleted meanwhile is not a problem.
    find storage bootstrap/cache ! -user www-data -exec chown -h www-data:www-data {} + || true
fi

$as_app php artisan optimize --no-interaction >/dev/null

[ "$1" = "php-fpm" ] && exec "$@"
exec $as_app "$@"
