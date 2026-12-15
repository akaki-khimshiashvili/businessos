#!/bin/sh
# Runs before every PHP role: cache config, routes, views and events for this container, then start the command.
set -e
cd /var/www/html
php artisan optimize --no-interaction >/dev/null
exec "$@"
