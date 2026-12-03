#!/bin/sh
# Siapkan aplikasi saat container mulai: migrasi database, cache, scheduler & queue di latar belakang.
set -e
cd /var/www/html
php artisan package:discover --ansi >/dev/null
php artisan storage:link >/dev/null 2>&1 || true
if [ "${AUTO_MIGRATE:-true}" = "true" ]; then
    php artisan migrate --force
fi
php artisan optimize
chown -R www-data:www-data storage bootstrap/cache
# scheduler (backup, dll.) & antrean
( while true; do su -s /bin/sh www-data -c "php artisan schedule:run" >/dev/null 2>&1; sleep 60; done ) &
( while true; do su -s /bin/sh www-data -c "php artisan queue:work --sleep=3 --tries=3 --max-time=3600"; sleep 5; done ) &
exec "$@"
