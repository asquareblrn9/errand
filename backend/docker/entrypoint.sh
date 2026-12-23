#!/bin/sh
# Roles: web | worker | scheduler | migrate | <any command>
set -e
cd /var/www/html

cache_config() {
  php artisan config:cache
  php artisan route:cache
  php artisan event:cache
  php artisan view:cache
}

case "$1" in
  web)
    cache_config
    php artisan app:preflight --skip-connections
    exec apache2-foreground
    ;;
  worker)
    cache_config
    exec php artisan horizon
    ;;
  scheduler)
    cache_config
    exec php artisan schedule:work
    ;;
  migrate)
    # Run once per release, before web/worker roll out
    cache_config
    php artisan migrate --force
    exec php artisan app:preflight
    ;;
  *)
    exec "$@"
    ;;
esac
