#!/bin/bash
set -euo pipefail
cd "$(dirname "$0")/../.."
unset HOSTING_MODE
source deploy/install-pi-production.sh
[[ "$HOSTING_MODE" == tunnel ]]
source deploy/caddy-platform.sh

[[ "$(caddy_platform armhf armv6l)" == 'arch=arm&arm=6' ]]
[[ "$(caddy_platform armhf armv7l)" == 'arch=arm&arm=7' ]]
[[ "$(caddy_platform armhf aarch64)" == 'arch=arm&arm=7' ]]
[[ "$(caddy_platform arm64 aarch64)" == 'arch=arm64' ]]
if caddy_platform amd64 x86_64 2>/dev/null; then exit 1; fi

APP_DIR="$(mktemp -d)"
trap 'rm -rf "$APP_DIR"' EXIT
mkdir -p "$APP_DIR"/{database,public/build}
touch "$APP_DIR/public/build/manifest.json"
echo existing > "$APP_DIR/database/database.sqlite"
echo APP_KEY=existing > "$APP_DIR/.env"
apt-get() { echo "$*" >> "$APP_DIR/packages"; }
apt-cache() { echo '  Candidate: 2.2.1-2'; }
dpkg() {
    case "$1" in
        --print-architecture) echo armhf ;;
        --compare-versions) [[ "$2 $3 $4" == "2.2.1-2 ge 2" ]] ;;
    esac
}
php() { echo 8.4; }
DOMAIN=bbq.example.com
CLOUDFLARE_API_TOKEN=
SKIP_DDNS=0
prompt_missing_vars </dev/null
[[ "$SKIP_DDNS" == 1 ]]
PHP_VERSION=
GPIO_BACKEND=auto
SKIP_MAVERICK=0
SKIP_CADDY=0
install_system_packages
[[ "$GPIO_BACKEND" == gpiod ]]
[[ "$(grep -c '^install ' "$APP_DIR/packages")" == 2 ]]
grep -qw acl "$APP_DIR/packages"
grep -qw fonts-dejavu-core "$APP_DIR/packages"
grep -qw caddy "$APP_DIR/packages"
grep -q libgpiod-dev "$APP_DIR/packages"
grep -q php8.4-fpm "$APP_DIR/packages"
if grep -qw cron "$APP_DIR/packages"; then exit 1; fi

# Check the permission plan without modifying real ownership or requiring Linux ACLs.
(
    APP_USER=bbqowner
    touch "$APP_DIR/database/database.sqlite-wal" "$APP_DIR/database/database.sqlite-shm"
    mkdir -p "$APP_DIR"/{storage/logs,storage/framework,bootstrap/cache,bin}
    touch "$APP_DIR/storage/logs/laravel.log"
    export ACL_LOG="$APP_DIR/acl.log"
    printf '%s\n' '#!/bin/sh' 'echo "$*" >> "$ACL_LOG"' > "$APP_DIR/bin/setfacl"
    chmod +x "$APP_DIR/bin/setfacl"
    export PATH="$APP_DIR/bin:$PATH"
    chown() { :; }
    find() {
        if [[ "$1" == "$APP_DIR/storage" ]]; then
            [[ "$*" == *"storage/app/backups"*"-prune"* ]]
        else
            command find "$@"
        fi
    }
    fix_laravel_permissions
    grep -F 'd:u:bbqowner:rwx,d:g:www-data:rwx' "$ACL_LOG" | grep -F "$APP_DIR/storage/logs" >/dev/null
    for path in storage/logs/laravel.log database/database.sqlite-{wal,shm}; do
        grep -F 'u:bbqowner:rw,g:www-data:rw' "$ACL_LOG" | grep -F "$APP_DIR/$path" >/dev/null
    done
)

# Simulate Linux ss output, including a failed previous install on the Pi-hole port.
(
    systemctl() { echo 123; }
    ss() { echo "$listeners"; }
    site="$APP_DIR/site"
    listeners=""
    [[ "$(select_tunnel_port "$site" "")" == 8080 ]]
    render_caddyfile Caddyfile.tunnel > "$site"
    listeners='LISTEN 0 200 0.0.0.0:8080 0.0.0.0:* users:(("pihole-FTL",pid=42,fd=3))'
    CADDY_PORT="$(select_tunnel_port "$site" "")"
    [[ "$CADDY_PORT" == 8082 ]]
    render_caddyfile Caddyfile.tunnel > "$site"
    grep -Fxq "http://$DOMAIN:8082 {" "$site"
    print_summary > "$APP_DIR/ports"
    grep -Fq 'http://127.0.0.1:8082/up' "$APP_DIR/ports"
    listeners='LISTEN 0 511 127.0.0.1:8082 0.0.0.0:* users:(("caddy",pid=123,fd=9))'
    [[ "$(select_tunnel_port "$site" "")" == 8082 ]]
    [[ "$(select_tunnel_port "$site" 9000)" == 9000 ]]
    listeners="$listeners
LISTEN 0 200 [::]:8080 [::]:*
LISTEN 0 200 *:8082 *:*"
    [[ "$(select_tunnel_port "$site" "")" == 8083 ]]
    for invalid in 8080 8081 65536 0 foo; do
        if select_tunnel_port "$site" "$invalid" 2>/dev/null; then exit 1; fi
    done
)

# No root access, real credentials or system services required.
systemctl() { echo "$*" >> "$APP_DIR/services"; }
mkdir -p "$APP_DIR/etc/systemd/system"
TUNNEL_TOKEN_FILE="$APP_DIR/input"
echo example-token > "$TUNNEL_TOKEN_FILE"
configure_tunnel_service "$APP_DIR/etc"
cmp deploy/systemd/cloudflared.service "$APP_DIR/etc/systemd/system/cloudflared.service"
[[ "$(cat "$APP_DIR/etc/cloudflared/alexbbq.token")" == example-token ]]
[[ -n "$(find "$APP_DIR/etc/cloudflared" -name alexbbq.token -perm 0600)" ]]
if grep -q example-token "$APP_DIR/services" "$APP_DIR/.env"; then exit 1; fi
unset TUNNEL_TOKEN_FILE
# An existing service must be reused without a token prompt.
install_tunnel_connector </dev/null
[[ "$(grep -c '^enable --now cloudflared.service$' "$APP_DIR/services")" == 1 ]]

run_as_app_user() { echo "$*" >> "$APP_DIR/commands"; }
chown() { :; }
sqlite3() { echo 1; }
deploy_laravel_app
grep -q existing "$APP_DIR/database/database.sqlite"
if grep -Eq 'key:generate|db:seed' "$APP_DIR/commands"; then exit 1; fi
grep -q reverb:configure "$APP_DIR/commands"
grep -q webpush:configure "$APP_DIR/commands"
cat >> "$APP_DIR/.env" <<'EOF'
REVERB_APP_ID=123456
REVERB_APP_KEY=example
REVERB_APP_SECRET=secret
VAPID_PUBLIC_KEY="public"
VAPID_PRIVATE_KEY=private
CLOUDFLARE_API_TOKEN=old
B2_APPLICATION_KEY=existing-key
B2_PREFIX=custom
EOF
: > "$APP_DIR/commands"
deploy_laravel_app
if grep -Eq 'key:generate|reverb:configure|webpush:configure|touch|config:clear' "$APP_DIR/commands"; then exit 1; fi
grep -q 'migrate --force' "$APP_DIR/commands"

# A change of GPIO backend must force a rebuild even with unchanged source.
readelf() { echo "Shared library: [libgpiod.so.3]"; }
install_maverick_sudoers() { :; }
touch "$APP_DIR/maverick"
chmod +x "$APP_DIR/maverick"
build_maverick
if grep -q 'make -B' "$APP_DIR/commands"; then exit 1; fi
GPIO_BACKEND=pigpio
build_maverick
grep -q 'make -B GPIO_BACKEND=pigpio' "$APP_DIR/commands"
GPIO_BACKEND=gpiod
echo '# keep me' >> "$APP_DIR/.env"
configure_production_env
grep -Fxq 'php artisan pwa:generate' "$APP_DIR/commands"
ln "$APP_DIR/.env" "$APP_DIR/first-run"
configure_production_env
[[ "$APP_DIR/.env" -ef "$APP_DIR/first-run" ]]
grep -Fxq '# keep me' "$APP_DIR/.env"
grep -Fxq APP_KEY=existing "$APP_DIR/.env"
grep -Fxq 'CLOUDFLARE_API_TOKEN=' "$APP_DIR/.env"
grep -Fxq "APP_URL=https://$DOMAIN" "$APP_DIR/.env"
grep -Fxq 'B2_BACKUPS_ENABLED=false' "$APP_DIR/.env"
grep -Fxq 'B2_APPLICATION_KEY=existing-key' "$APP_DIR/.env"
grep -Fxq 'B2_PREFIX=custom' "$APP_DIR/.env"
[[ $(grep -c '^B2_' "$APP_DIR/.env") == 6 ]]
if grep -q '^SESSION_SECURE_COOKIE=' "$APP_DIR/.env"; then exit 1; fi
if grep -Eq '^MAVERICK_(SCRIPT|USE_SUDO)=' "$APP_DIR/.env"; then exit 1; fi
grep -Fxq 'REVERB_SERVER_PORT=8081' "$APP_DIR/.env"
render_caddyfile Caddyfile.tunnel > "$APP_DIR/Caddyfile"
grep -Fxq "http://$DOMAIN:8080 {" "$APP_DIR/Caddyfile"
grep -Fq 'bind 127.0.0.1' "$APP_DIR/Caddyfile"
grep -Fq 'php8.4-fpm.sock' "$APP_DIR/Caddyfile"
grep -Fq 'reverb.caddy' "$APP_DIR/Caddyfile"
if grep -q CLOUDFLARE_API_TOKEN "$APP_DIR/Caddyfile"; then exit 1; fi

crontab() { :; }
sudo() {
    case "$*" in
        *'crontab -l') cat "$APP_DIR/jobs" ;;
        *'crontab -') cat > "$APP_DIR/jobs" ;;
        *) return 1 ;;
    esac
}
echo '*/5 * * * * /other/cloudflare-ddns.sh' > "$APP_DIR/jobs"
echo "*/5 * * * * $APP_DIR/cloudflare-ddns.sh" >> "$APP_DIR/jobs"
install_cloudflare_ddns
install_cloudflare_ddns
[[ "$(cat "$APP_DIR/jobs")" == '*/5 * * * * /other/cloudflare-ddns.sh' ]]

for SKIP_CADDY in 0 1; do
    print_summary > "$APP_DIR/summary"
    grep -Fq "manually create a proxied CNAME for $DOMAIN" "$APP_DIR/summary"
    grep -Fq '<TUNNEL-UUID>.cfargotunnel.com' "$APP_DIR/summary"
done

HOSTING_MODE=direct
CLOUDFLARE_API_TOKEN='test&data|suffix='
CLOUDFLARE_ZONE_ID=test
SKIP_DDNS=0
prompt_missing_vars </dev/null
[[ "$SKIP_DDNS" == 0 ]]
configure_production_env
grep -Fxq "CLOUDFLARE_API_TOKEN=$CLOUDFLARE_API_TOKEN" "$APP_DIR/.env"
grep -Fxq "CLOUDFLARE_DNS_RECORD=$DOMAIN" "$APP_DIR/.env"
SKIP_MAVERICK=1
: > "$APP_DIR/packages"
install_system_packages
grep -qw cron "$APP_DIR/packages"
if grep -Eq 'caddy|libgpiod|build-essential' "$APP_DIR/packages"; then exit 1; fi
install_tunnel_connector </dev/null
[[ "$(grep -c '^enable --now cloudflared.service$' "$APP_DIR/services")" == 1 ]]
render_caddyfile Caddyfile.example | grep -F 'dns cloudflare' > /dev/null
print_summary > "$APP_DIR/summary"
if grep -q CNAME "$APP_DIR/summary"; then exit 1; fi
install_backup_timer "$APP_DIR/etc/systemd/system"
grep -Fxq "WorkingDirectory=$APP_DIR" "$APP_DIR/etc/systemd/system/alexbbq-backup.service"
grep -Fxq "User=$APP_USER" "$APP_DIR/etc/systemd/system/alexbbq-backup.service"
grep -Fxq 'ExecStart=/usr/bin/php artisan bbq:backup --isolated=1' "$APP_DIR/etc/systemd/system/alexbbq-backup.service"
grep -Fxq 'enable --now alexbbq-backup.timer' "$APP_DIR/services"
echo 'Pi installer checks passed'
