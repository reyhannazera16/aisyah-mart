#!/usr/bin/env bash
# ============================================================================
#  Aisyah Mart — update server (dipanggil GitHub Actions runner setiap ada push)
#
#      sudo aisyah-mart-update            update bila ada versi baru di GitHub
#      sudo aisyah-mart-update --force    bangun ulang walaupun tidak ada perubahan
#
#  Hanya bekerja bila ada commit baru. Bila ada perubahan:
#  mode perawatan → ambil kode → composer/npm (hanya bila berubah) → migrasi → cache → hidup lagi.
#  Gagal di tengah jalan? Aplikasi otomatis kembali ke versi sebelumnya.
#  IP server juga dicek ulang: bila berubah dan tidak memakai domain, APP_URL disesuaikan.
# ============================================================================
set -Eeuo pipefail

CONF=/etc/aisyah-mart.conf
[[ $EUID -eq 0 ]] || { echo "Jalankan dengan sudo: sudo aisyah-mart-update" >&2; exit 1; }
[[ -f $CONF ]] || { echo "Belum terpasang. Jalankan dulu: sudo bash setup.sh" >&2; exit 1; }
# shellcheck disable=SC1090
. "$CONF"
APP_USER="${APP_USER:-www-data}"; APP_HOME="${APP_HOME:-/var/lib/aisyah-mart}"; PHP_V="${PHP_V:-8.3}"
FORCE=0; [[ ${1:-} == --force ]] && FORCE=1

log() { printf '[%s] %s\n' "$(date '+%H:%M:%S')" "$*"; }
as_app() { sudo -u "$APP_USER" -H env HOME="$APP_HOME" COMPOSER_HOME="$APP_HOME/.composer" npm_config_cache="$APP_HOME/.npm" "$@"; }
exec 9>/var/lock/aisyah-mart-update.lock
flock -n 9 || { log "Update lain sedang berjalan, dilewati."; exit 0; }

cd "$APP_DIR"
as_app git fetch --quiet origin "$BRANCH"
OLD=$(as_app git rev-parse HEAD)
NEW=$(as_app git rev-parse "origin/$BRANCH")

# ── IP & port: sesuaikan bila berubah (tanpa domain tunnel) ──
detect_ip() {
    local ip
    ip=$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for (i=1;i<=NF;i++) if ($i=="src") {print $(i+1); exit}}')
    [[ -n $ip ]] || ip=$(hostname -I 2>/dev/null | awk '{print $1}')
    echo "${ip:-127.0.0.1}"
}
IP=$(detect_ip)
WANT_URL=$([[ -n ${DOMAIN:-} ]] && echo "https://$DOMAIN" || echo "http://$IP:$PORT")
CUR_URL=$({ grep -E '^APP_URL=' .env || true; } | head -1 | cut -d= -f2-)
URL_CHANGED=0
if [[ $CUR_URL != "$WANT_URL" ]]; then
    sed -i -E "s|^APP_URL=.*|APP_URL=$WANT_URL|" .env
    URL_CHANGED=1
    log "Alamat server berubah: $CUR_URL → $WANT_URL"
fi

if [[ $OLD == "$NEW" && $FORCE == 0 ]]; then
    if [[ $URL_CHANGED == 1 ]]; then as_app php artisan config:cache >/dev/null; fi
    log "Tidak ada update (versi $(as_app git rev-parse --short HEAD))."
    exit 0
fi

log "Update ${OLD:0:7} → ${NEW:0:7}"
as_app git log --oneline "$OLD..$NEW" 2>/dev/null | head -20 | sed 's/^/    /' || true
CHANGED=$(as_app git diff --name-only "$OLD" "$NEW" || true)
changed() { [[ $FORCE == 1 ]] || grep -qE "$1" <<<"$CHANGED"; }

rollback() {
    log "GAGAL — kembali ke versi ${OLD:0:7}"
    as_app git reset --hard "$OLD" --quiet || true
    as_app composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-progress -q || true
    as_app npm run build >/dev/null 2>&1 || true
    as_app php artisan optimize >/dev/null 2>&1 || true
    as_app php artisan up || true
    exit 1
}
trap rollback ERR

as_app php artisan down --retry=15 --refresh=15 || true
as_app git reset --hard "$NEW" --quiet

if changed '^(composer\.(json|lock))$'; then
    log "Memasang paket PHP…"
    as_app composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-progress
fi
if changed '^package(-lock)?\.json$'; then
    log "Memasang paket Node…"
    as_app npm ci --no-audit --no-fund
fi
if changed '^(resources/|vite\.config|package(-lock)?\.json|tsconfig|components\.json)' || [[ ! -f public/build/manifest.json ]]; then
    log "Membangun tampilan…"
    as_app npm run build
fi
if changed '^database/migrations/'; then
    log "Menjalankan migrasi database…"
fi
as_app php artisan migrate --force
as_app php artisan optimize:clear >/dev/null
as_app php artisan optimize >/dev/null
as_app php artisan queue:restart >/dev/null
trap - ERR

# skrip update ini sendiri ikut diperbarui
install -m 755 -o root -g root "$APP_DIR/update.sh" /usr/local/bin/aisyah-mart-update
systemctl reload "php$PHP_V-fpm" || systemctl restart "php$PHP_V-fpm"
systemctl restart aisyah-mart-queue 2>/dev/null || true
as_app php artisan up

if curl -fsS -o /dev/null "http://127.0.0.1:$PORT/up"; then
    log "Selesai. Aisyah Mart versi ${NEW:0:7} berjalan di http://$IP:$PORT"
else
    log "PERINGATAN: aplikasi belum menjawab di port $PORT — cek $APP_DIR/storage/logs/laravel.log"
    exit 1
fi
