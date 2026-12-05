#!/usr/bin/env bash
# ============================================================================
#  Aisyah Mart — instalasi server otomatis (Ubuntu 22.04/24.04, Debian 12)
#
#  Cara pakai (cukup sekali, sebagai root):
#      curl -fsSL https://raw.githubusercontent.com/reyhannazera16/aisyah-mart/main/setup.sh | sudo bash
#  atau dari folder hasil clone:
#      sudo bash setup.sh
#
#  Pilihan (opsional, lewat variabel lingkungan):
#      DOMAIN=aisyahamart.skynest.my.id   alamat Cloudflare Tunnel (APP_URL jadi https://DOMAIN)
#      PORT=8080                          port yang diinginkan (bila terpakai, dicari port kosong berikutnya)
#      APP_DIR=/var/www/aisyah-mart
#      BRANCH=main
#      RUNNER_USER=github-runner   user GitHub Actions runner (otomatis dideteksi bila kosong)
#      ADMIN_EMAIL=admin@aisyahmart.id
#
#  Yang dipasang: PHP 8.3 + FPM, Nginx, MariaDB, Composer, Node.js 22, antrean (queue) & scheduler,
#  database + akun admin, build tampilan, dan izin agar runner GitHub Actions bisa menjalankan update.
#  Aman dijalankan ulang: data & password yang sudah ada tidak ditimpa.
# ============================================================================
set -Eeuo pipefail

REPO_URL="${REPO_URL:-https://github.com/reyhannazera16/aisyah-mart.git}"
BRANCH="${BRANCH:-main}"
APP_DIR="${APP_DIR:-/var/www/aisyah-mart}"
PORT_WANTED="${PORT:-8080}"
DOMAIN="${DOMAIN:-aisyahamart.skynest.my.id}"
ADMIN_EMAIL="${ADMIN_EMAIL:-admin@aisyahmart.id}"
PHP_V=8.3
CONF=/etc/aisyah-mart.conf
CRED=/root/aisyah-mart-credentials.txt
APP_USER=www-data
APP_HOME=/var/lib/aisyah-mart   # HOME untuk composer/npm milik www-data

c_ok() { printf '\033[1;32m✔ %s\033[0m\n' "$*"; }
c_step() { printf '\n\033[1;34m▶ %s\033[0m\n' "$*"; }
c_warn() { printf '\033[1;33m! %s\033[0m\n' "$*"; }
die() { printf '\033[1;31m✘ %s\033[0m\n' "$*" >&2; exit 1; }
trap 'die "Instalasi berhenti di baris $LINENO. Perbaiki masalahnya lalu jalankan ulang: sudo bash setup.sh"' ERR

[[ $EUID -eq 0 ]] || die "Jalankan sebagai root: sudo bash setup.sh"
. /etc/os-release
[[ "${ID:-}" == ubuntu || "${ID:-}" == debian || "${ID_LIKE:-}" == *debian* ]] || die "Hanya untuk Ubuntu/Debian (terdeteksi: ${PRETTY_NAME:-?})."
export DEBIAN_FRONTEND=noninteractive

# muat konfigurasi lama bila setup pernah dijalankan (port, domain, folder)
if [[ -f $CONF ]]; then
    # shellcheck disable=SC1090
    . "$CONF"
    PORT_WANTED="${PORT:-$PORT_WANTED}"
fi
DOMAIN="${DOMAIN:-aisyahamart.skynest.my.id}"

as_app() { sudo -u "$APP_USER" -H env HOME="$APP_HOME" COMPOSER_HOME="$APP_HOME/.composer" npm_config_cache="$APP_HOME/.npm" "$@"; }
rand() { php -r 'echo substr(str_replace(["+","/","="],"",base64_encode(random_bytes(64))),0,(int)($argv[1]??24));' "${1:-24}"; }

detect_ip() {
    local ip
    ip=$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for (i=1;i<=NF;i++) if ($i=="src") {print $(i+1); exit}}')
    [[ -n $ip ]] || ip=$(hostname -I 2>/dev/null | awk '{print $1}')
    echo "${ip:-127.0.0.1}"
}
port_busy() { ss -ltnH "( sport = :$1 )" 2>/dev/null | grep -q .; }
nginx_owns_port() { [[ -f /etc/nginx/sites-available/aisyah-mart ]] && grep -qE "listen[^;]*[: ]$1[ ;]" /etc/nginx/sites-available/aisyah-mart; }
pick_port() {
    local p=$1
    while port_busy "$p" && ! nginx_owns_port "$p"; do p=$((p + 1)); done
    echo "$p"
}
set_env() { # set_env KEY VALUE  (ganti atau tambahkan di .env)
    local k=$1 v=$2 f="$APP_DIR/.env"
    if grep -qE "^#?\s*$k=" "$f"; then
        sed -i -E "s|^#?\s*$k=.*|$k=${v//|/\\|}|" "$f"
    else
        echo "$k=$v" >>"$f"
    fi
}
get_env() { { grep -m1 -E "^$1=" "$APP_DIR/.env" 2>/dev/null || true; } | cut -d= -f2- | sed -E 's/^"(.*)"$/\1/'; }

# ─────────────────────────────────────────────────────────────── paket sistem
c_step "Memasang paket sistem (PHP $PHP_V, Nginx, MariaDB, Node.js 22, Composer)"
apt-get update -y
apt-get install -y ca-certificates curl gnupg lsb-release git unzip zip acl cron sudo software-properties-common iproute2
if ! apt-cache show "php$PHP_V-fpm" >/dev/null 2>&1; then
    if [[ $ID == ubuntu ]]; then
        add-apt-repository -y ppa:ondrej/php
    else
        curl -fsSL https://packages.sury.org/php/apt.gpg -o /usr/share/keyrings/sury-php.gpg
        echo "deb [signed-by=/usr/share/keyrings/sury-php.gpg] https://packages.sury.org/php/ $VERSION_CODENAME main" >/etc/apt/sources.list.d/sury-php.list
    fi
    apt-get update -y
fi
apt-get install -y nginx mariadb-server mariadb-client \
    "php$PHP_V-fpm" "php$PHP_V-cli" "php$PHP_V-mysql" "php$PHP_V-mbstring" "php$PHP_V-xml" "php$PHP_V-curl" \
    "php$PHP_V-zip" "php$PHP_V-gd" "php$PHP_V-intl" "php$PHP_V-bcmath" "php$PHP_V-opcache" "php$PHP_V-readline"

if ! command -v node >/dev/null || [[ $(node -v | sed 's/v\([0-9]*\).*/\1/') -lt 20 ]]; then
    curl -fsSL https://deb.nodesource.com/setup_22.x | bash -
    apt-get install -y nodejs
fi
if ! command -v composer >/dev/null; then
    curl -fsSL https://getcomposer.org/installer -o /tmp/composer-setup.php
    php /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer --quiet
    rm -f /tmp/composer-setup.php
fi
systemctl enable --now mariadb nginx "php$PHP_V-fpm" cron >/dev/null
c_ok "Paket sistem siap ($(php -r 'echo PHP_VERSION;'), node $(node -v))"

# ─────────────────────────────────────────────────────────────── kode aplikasi
c_step "Mengambil kode Aisyah Mart ke $APP_DIR"
install -d -o "$APP_USER" -g "$APP_USER" "$APP_HOME"
SRC_DIR="$(cd "$(dirname "${BASH_SOURCE[0]:-$0}")" 2>/dev/null && pwd || true)"
if [[ ! -d $APP_DIR/.git ]]; then
    mkdir -p "$(dirname "$APP_DIR")"
    if [[ -n $SRC_DIR && -f $SRC_DIR/artisan && -d $SRC_DIR/.git && $SRC_DIR != "$APP_DIR" ]]; then
        REPO_URL=$(git -C "$SRC_DIR" remote get-url origin 2>/dev/null || echo "$REPO_URL")
    fi
    git clone --branch "$BRANCH" "$REPO_URL" "$APP_DIR"
fi
chown -R "$APP_USER:$APP_USER" "$APP_DIR"
as_app git -C "$APP_DIR" config pull.ff only
as_app git -C "$APP_DIR" fetch --quiet origin "$BRANCH"
as_app git -C "$APP_DIR" reset --hard "origin/$BRANCH" --quiet
c_ok "Kode versi $(as_app git -C "$APP_DIR" rev-parse --short HEAD)"

# ─────────────────────────────────────────────────────────────── IP & port
IP=$(detect_ip)
PORT=$(pick_port "$PORT_WANTED")
[[ $PORT != "$PORT_WANTED" ]] && c_warn "Port $PORT_WANTED sudah dipakai program lain → memakai port $PORT"
if [[ -n $DOMAIN ]]; then APP_URL="https://$DOMAIN"; else APP_URL="http://$IP:$PORT"; fi
c_ok "Server: $IP, port $PORT"

# ─────────────────────────────────────────────────────────────── database
c_step "Menyiapkan database"
cd "$APP_DIR"
[[ -f .env ]] || { cp .env.example .env; chown "$APP_USER:$APP_USER" .env; }
DB_NAME=$(get_env DB_DATABASE); DB_USER=$(get_env DB_USERNAME); DB_PASS=$(get_env DB_PASSWORD)
if [[ -z $DB_PASS || $DB_USER == root ]]; then
    DB_NAME=aisyah_mart; DB_USER=aisyah; DB_PASS=$(rand 28)
fi
mysql -uroot <<SQL
CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
ALTER USER '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost';
FLUSH PRIVILEGES;
SQL
c_ok "Database $DB_NAME siap"

# ─────────────────────────────────────────────────────────────── .env
c_step "Menulis konfigurasi (.env)"
set_env APP_NAME '"Aisyah Mart"'
set_env APP_ENV production
set_env APP_DEBUG false
set_env APP_TIMEZONE Asia/Jakarta
set_env APP_URL "$APP_URL"
set_env LOG_LEVEL warning
set_env DB_CONNECTION mysql
set_env DB_HOST 127.0.0.1
set_env DB_PORT 3306
set_env DB_DATABASE "$DB_NAME"
set_env DB_USERNAME "$DB_USER"
set_env DB_PASSWORD "$DB_PASS"
set_env SESSION_DRIVER database
set_env QUEUE_CONNECTION database
set_env CACHE_STORE database
set_env TRUSTED_PROXIES '*'
set_env SEED_BUSINESS_NAME '"Aisyah Mart"'
set_env SEED_ADMIN_EMAIL "$ADMIN_EMAIL"
[[ -n $(get_env BACKUP_KEY) ]] || set_env BACKUP_KEY "$(rand 40)"
chown "$APP_USER:$APP_USER" .env && chmod 640 .env

# ─────────────────────────────────────────────────────────────── build aplikasi
c_step "Memasang dependensi & membangun tampilan (beberapa menit)"
as_app composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-progress
[[ -n $(get_env APP_KEY) ]] || as_app php artisan key:generate --force
as_app npm ci --no-audit --no-fund
as_app npm run build
as_app php artisan config:clear >/dev/null
as_app php artisan migrate --force
ADMIN_PASS=""
if [[ $(mysql -N -uroot -e "SELECT COUNT(*) FROM \`$DB_NAME\`.users") == 0 ]]; then
    # instalasi pertama: data awal (peran, gudang, satuan, metode bayar) + akun admin
    ADMIN_PASS=$(rand 14)
    set_env SEED_ADMIN_PASSWORD "$ADMIN_PASS"
    as_app php artisan db:seed --force
    set_env SEED_ADMIN_PASSWORD ""   # password admin tidak disimpan di .env
fi
as_app php artisan storage:link >/dev/null 2>&1 || true
as_app php artisan optimize:clear >/dev/null
as_app php artisan optimize
chmod -R ug+rwX storage bootstrap/cache
c_ok "Aplikasi terpasang"

# ─────────────────────────────────────────────────────────────── nginx + php-fpm
c_step "Mengatur web server (Nginx port $PORT)"
cat >/etc/nginx/sites-available/aisyah-mart <<NGINX
server {
    listen $PORT default_server;
    listen [::]:$PORT default_server;
    server_name _;
    root $APP_DIR/public;
    index index.php;
    client_max_body_size 25M;
    charset utf-8;

    location / { try_files \$uri \$uri/ /index.php?\$query_string; }
    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }
    location ~* ^/build/ { expires 1y; access_log off; add_header Cache-Control "public, immutable"; try_files \$uri =404; }

    location ~ ^/index\.php(/|$) {
        fastcgi_pass unix:/run/php/php$PHP_V-fpm.sock;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_hide_header X-Powered-By;
        fastcgi_read_timeout 120;
    }
    location ~ /\.(?!well-known).* { deny all; }
}
NGINX
ln -sf /etc/nginx/sites-available/aisyah-mart /etc/nginx/sites-enabled/aisyah-mart
# situs bawaan nginx (port 80) tidak dipakai bila bentrok
[[ $PORT == 80 ]] && rm -f /etc/nginx/sites-enabled/default
sed -i -E 's/^;?upload_max_filesize.*/upload_max_filesize = 25M/; s/^;?post_max_size.*/post_max_size = 25M/' "/etc/php/$PHP_V/fpm/php.ini"
nginx -t >/dev/null
systemctl reload nginx
systemctl restart "php$PHP_V-fpm"
if command -v ufw >/dev/null && ufw status | grep -q "Status: active"; then
    ufw allow "$PORT/tcp" >/dev/null && c_ok "Firewall: port $PORT dibuka (untuk kasir di jaringan toko)"
fi

# ─────────────────────────────────────────────────────────────── antrean & jadwal
c_step "Mengaktifkan antrean (queue) & jadwal otomatis (backup, dll.)"
cat >/etc/systemd/system/aisyah-mart-queue.service <<UNIT
[Unit]
Description=Aisyah Mart queue worker
After=network.target mariadb.service

[Service]
User=$APP_USER
Group=$APP_USER
WorkingDirectory=$APP_DIR
ExecStart=/usr/bin/php artisan queue:work --sleep=3 --tries=3 --max-time=3600
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
UNIT
systemctl daemon-reload
systemctl enable --now aisyah-mart-queue >/dev/null
systemctl restart aisyah-mart-queue
echo "* * * * * $APP_USER cd $APP_DIR && php artisan schedule:run >> /dev/null 2>&1" >/etc/cron.d/aisyah-mart
chmod 644 /etc/cron.d/aisyah-mart
c_ok "Queue & scheduler aktif"

# ─────────────────────────────────────────────────────────────── update otomatis (GitHub Actions runner)
c_step "Menyiapkan update otomatis"
install -m 755 -o root -g root "$APP_DIR/update.sh" /usr/local/bin/aisyah-mart-update
RUNNER_USER="${RUNNER_USER:-}"
if [[ -z $RUNNER_USER ]]; then
    RUNNER_USER=$(ps -eo user:32,args | awk '!f && /Runner\.(Listener|Worker)/ && !/awk/ {f=1; print $1}')
fi
if [[ -z $RUNNER_USER ]]; then
    svc=$(systemctl list-units --type=service --all --no-legend 'actions.runner.*' 2>/dev/null | awk 'NR==1 {print $1}')
    [[ -n $svc ]] && RUNNER_USER=$(systemctl show -p User --value "$svc")
fi
if [[ -n $RUNNER_USER && $RUNNER_USER != root ]]; then
    echo "$RUNNER_USER ALL=(root) NOPASSWD: /usr/local/bin/aisyah-mart-update" >/etc/sudoers.d/aisyah-mart
    chmod 440 /etc/sudoers.d/aisyah-mart
    visudo -cf /etc/sudoers.d/aisyah-mart >/dev/null
    c_ok "Runner GitHub Actions (user: $RUNNER_USER) boleh menjalankan update"
elif [[ $RUNNER_USER == root ]]; then
    c_ok "Runner GitHub Actions berjalan sebagai root"
else
    c_warn "Runner GitHub Actions tidak terdeteksi. Setelah runner dipasang, jalankan ulang: sudo RUNNER_USER=<user-runner> bash setup.sh"
fi

cat >"$CONF" <<CFG
# dibuat oleh setup.sh — dibaca oleh update.sh
APP_DIR=$APP_DIR
BRANCH=$BRANCH
PORT=$PORT
DOMAIN=$DOMAIN
APP_USER=$APP_USER
APP_HOME=$APP_HOME
PHP_V=$PHP_V
CFG
chmod 644 "$CONF"

if [[ -n $ADMIN_PASS ]]; then
    umask 077
    cat >"$CRED" <<TXT
Aisyah Mart — akun awal (dibuat $(date '+%d-%m-%Y %H:%M'))
Alamat : $APP_URL
Email  : $ADMIN_EMAIL
Password: $ADMIN_PASS
Segera ganti password setelah login pertama, lalu hapus file ini.
TXT
fi

# ─────────────────────────────────────────────────────────────── selesai
for i in {1..10}; do curl -fsS -o /dev/null "http://127.0.0.1:$PORT/up" && break; sleep 1; done
if curl -fsS -o /dev/null "http://127.0.0.1:$PORT/up"; then c_ok "Aplikasi menjawab di port $PORT"; else c_warn "Aplikasi belum menjawab di port $PORT — cek: journalctl -u php$PHP_V-fpm, /var/log/nginx/error.log, $APP_DIR/storage/logs"; fi

cat <<DONE

$(printf '\033[1;32m')══════════════════════════ AISYAH MART SIAP ══════════════════════════$(printf '\033[0m')
  IP Server               : $IP
  Port Aplikasi           : $PORT
  Alamat di jaringan toko : http://$IP:$PORT
$(if [[ -n $DOMAIN ]]; then echo "  Domain Cloudflare Tunnel: https://$DOMAIN"; fi)
  Target CF Tunnel        : http://127.0.0.1:$PORT   (atau http://$IP:$PORT jika cloudflared di server lain)
$(if [[ -n $ADMIN_PASS ]]; then echo "  Akun admin              : lihat  sudo cat $CRED"; fi)
  Update                  : otomatis lewat GitHub Actions setiap push ke '$BRANCH',
                            atau manual:  sudo aisyah-mart-update
  Ubah domain tunnel      : sudo DOMAIN=domainbaru.com bash $APP_DIR/setup.sh
DONE
