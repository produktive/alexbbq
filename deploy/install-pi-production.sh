#!/bin/bash
# Fresh Raspberry Pi production install for Alex BBQ.
#
# Clone the repo first, then run this script from the project root.
# Create a remotely managed tunnel in Cloudflare before the first install.
#   sudo DOMAIN=bbq.example.com ./deploy/install-pi-production.sh
#
# Optional env:
#   APP_DIR=/var/www/alexbbq     (default: directory containing this repo)
#   APP_USER=pi                  (owner of app files; runs composer/artisan)
#   DOMAIN=bbq.example.com       (required — public hostname)
#   HOSTING_MODE=tunnel           (default, or direct for public IP hosting)
#   TUNNEL_TOKEN_FILE=/path       (optional for new connectors, otherwise prompted)
#   CLOUDFLARE_API_TOKEN=...     (direct mode only — Zone DNS Edit for ACME)
#   CLOUDFLARE_ZONE_ID=...        (required for DDNS — or prompted)
#   CLOUDFLARE_DNS_RECORD=...     (optional — defaults to DOMAIN)
#   SKIP_DDNS=1                   (skip Cloudflare DDNS cron setup)
#   SKIP_MAVERICK=1               (skip receiver daemon build)
#   CADDY_PORT=8082              (optional fixed tunnel port, excluding 8081)
#   SKIP_CADDY=1                 (skip Caddy install — already configured)
#   GPIO_BACKEND=auto            (auto, gpiod or pigpio)
#
# Pi Zero W notes:
#   - Frontend assets are committed in public/build/ — no Node.js on the Pi.
#   - Tunnel mode uses distribution Caddy. Direct mode needs the DNS plugin.
#   - Do not run `caddy start`; use systemctl only.
set -euo pipefail

DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
APP_DIR="${APP_DIR:-$DIR}"
source "$DIR/deploy/update-env.sh"
source "$DIR/deploy/tunnel-port.sh"
CADDY_PORT="${CADDY_PORT:-}"
APP_USER="${APP_USER:-${SUDO_USER:-pi}}"
DOMAIN="${DOMAIN:-}"
HOSTING_MODE="${HOSTING_MODE:-tunnel}"
CLOUDFLARE_API_TOKEN="${CLOUDFLARE_API_TOKEN:-}"
CLOUDFLARE_ZONE_ID="${CLOUDFLARE_ZONE_ID:-}"
CLOUDFLARE_DNS_RECORD="${CLOUDFLARE_DNS_RECORD:-}"
PHP_VERSION="${PHP_VERSION:-}"
GPIO_BACKEND="${GPIO_BACKEND:-auto}"
SKIP_MAVERICK="${SKIP_MAVERICK:-0}"
SKIP_CADDY="${SKIP_CADDY:-0}"
SKIP_DDNS="${SKIP_DDNS:-0}"

log() { echo "==> $*"; }
die() { echo "Error: $*" >&2; exit 1; }

run_as_app_user() (
    cd "$APP_DIR"
    exec sudo -u "$APP_USER" -H -- "$@"
)

require_root() {
    if [[ "$(id -u)" -ne 0 ]]; then
        die "Run as root: sudo $0"
    fi
}

prompt_missing_vars() {
    case "$HOSTING_MODE" in
        direct) ;;
        tunnel) SKIP_DDNS=1 ;;
        *) die "HOSTING_MODE must be direct or tunnel" ;;
    esac
    if [[ -z "$DOMAIN" ]]; then
        read -r -p "Public domain (e.g. bbq.example.com): " DOMAIN
    fi
    [[ "$DOMAIN" =~ ^[a-zA-Z0-9.-]+$ ]] || die "Enter a hostname without a scheme, port or path"
    if [[ "$HOSTING_MODE" == tunnel ]]; then
        return
    fi
    if [[ -z "$CLOUDFLARE_API_TOKEN" ]]; then
        read -rs -p "Cloudflare API token (Zone DNS Edit): " CLOUDFLARE_API_TOKEN
        echo
    fi
    [[ -n "$CLOUDFLARE_API_TOKEN" ]] || die "CLOUDFLARE_API_TOKEN is required"

    if [[ "$SKIP_DDNS" != "1" ]]; then
        CLOUDFLARE_DNS_RECORD="${CLOUDFLARE_DNS_RECORD:-$DOMAIN}"
        if [[ -z "$CLOUDFLARE_ZONE_ID" ]]; then
            read -r -p "Cloudflare Zone ID (for DDNS): " CLOUDFLARE_ZONE_ID
        fi
    fi
}

install_system_packages() {
    log "Installing system packages"
    apt-get update
    apt-get install -y git curl ca-certificates sqlite3 "php${PHP_VERSION}-cli"
    local active
    active="$(php -r 'if (PHP_VERSION_ID < 80401) exit(1); echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')" ||
        die "Locked dependencies require PHP 8.4.1 or newer. Use Raspberry Pi OS Trixie or a compatible PHP repository."
    PHP_VERSION="${PHP_VERSION:-$active}"
    [[ "$active" == "$PHP_VERSION" ]] || die "Default PHP is $active. Select PHP $PHP_VERSION with update-alternatives first."
    log "Using PHP $PHP_VERSION on $(dpkg --print-architecture) ($(uname -m))"

    # Resolve extensions against the active CLI, then install remaining packages together.
    local -a packages
    packages=(acl fonts-dejavu-core "php${PHP_VERSION}"-{fpm,curl,intl,xml,mbstring,sqlite3,bcmath,zip,gd})
    if [[ "$SKIP_DDNS" != 1 ]]; then packages+=(cron jq); fi
    if [[ "$HOSTING_MODE" == tunnel && "$SKIP_CADDY" != 1 ]]; then packages+=(caddy iproute2); fi

    if [[ "$SKIP_MAVERICK" != "1" ]]; then
        packages+=(libsqlite3-dev build-essential)
        if [[ "$GPIO_BACKEND" == auto ]]; then
            local candidate
            candidate="$(LC_ALL=C apt-cache policy libgpiod-dev | awk '/Candidate:/ {print $2}')"
            if [[ -n "$candidate" && "$candidate" != "(none)" ]] && dpkg --compare-versions "$candidate" ge 2; then
                GPIO_BACKEND=gpiod
            else
                GPIO_BACKEND=pigpio
            fi
        fi
        case "$GPIO_BACKEND" in
            gpiod) packages+=(libgpiod-dev) ;;
            pigpio)
                if grep -aq 'brcm,bcm2712' /proc/device-tree/compatible 2>/dev/null; then
                    die "Pi 5 family requires libgpiod 2. Use Trixie or SKIP_MAVERICK=1."
                fi ;;
            *) die "Unknown GPIO_BACKEND: $GPIO_BACKEND" ;;
        esac
    fi
    apt-get install -y "${packages[@]}"
    if [[ "$SKIP_MAVERICK" != 1 && "$GPIO_BACKEND" == pigpio ]]; then
        "$DIR/deploy/install-pigpio.sh"
    fi
}

install_tunnel_connector() {
    [[ "$HOSTING_MODE" == tunnel ]] || return 0

    # Dashboard-installed services may use a different binary or token location.
    if systemctl cat cloudflared.service >/dev/null 2>&1; then
        log "Reusing existing cloudflared service"
        if ! systemctl is-enabled --quiet cloudflared.service || ! systemctl is-active --quiet cloudflared.service; then
            systemctl enable --now cloudflared.service
        fi
        return
    fi

    local source=/etc/apt/sources.list.d/cloudflared.list
    local key=/usr/share/keyrings/cloudflare-main.gpg
    local tmp
    if ! apt-cache show cloudflared >/dev/null 2>&1; then
        [[ ! -e "$source" ]] || die "Check $source. Apt cannot find cloudflared."
        tmp="$(mktemp)"
        curl -fsSL --retry 3 https://pkg.cloudflare.com/cloudflare-main.gpg -o "$tmp"
        install -D -m 644 "$tmp" "$key"
        rm -f "$tmp"
        echo "deb [signed-by=$key] https://pkg.cloudflare.com/cloudflared any main" > "$source"
        # The other indexes were refreshed by install_system_packages.
        apt-get update -o "Dir::Etc::sourcelist=$source" -o Dir::Etc::sourceparts=- -o APT::Get::List-Cleanup=0
    fi
    apt-get install -y cloudflared
    /usr/bin/cloudflared --version || die "cloudflared cannot run on this Pi"

    configure_tunnel_service /etc
}

configure_tunnel_service() {
    local etc="$1" token
    local token_file="$etc/cloudflared/alexbbq.token"
    if [[ -n "${TUNNEL_TOKEN_FILE:-}" ]]; then
        token="$(cat "$TUNNEL_TOKEN_FILE")"
    else
        read -rs -p "Cloudflare Tunnel token (only the token after service install): " token || die "Provide a tunnel token or TUNNEL_TOKEN_FILE"
        echo
    fi
    [[ -n "$token" && "$token" != *[[:space:]]* ]] || die "Enter only the tunnel token, without the installation command"
    mkdir -p "$etc/cloudflared"
    install -m 600 /dev/null "$token_file"
    printf '%s' "$token" > "$token_file"
    unset token
    install -m 644 "$DIR/deploy/systemd/cloudflared.service" "$etc/systemd/system/cloudflared.service"
    systemctl enable --now cloudflared.service || die "Check $token_file and restart cloudflared before retrying"
}

install_composer() {
    if command -v composer >/dev/null 2>&1; then
        log "Composer already installed"
        return
    fi

    log "Installing Composer"
    local tmp
    tmp="$(mktemp)"
    curl -fsSL https://getcomposer.org/installer -o "$tmp"
    php "$tmp" -- --install-dir=/usr/local/bin --filename=composer
    rm -f "$tmp"
}

fix_app_ownership() {
    # A sudo clone is root-owned. Once transferred, git needs no safe.directory exception.
    if [[ "$(stat -c %U "$APP_DIR")" != "$APP_USER" ]] ||
        [[ -d "$APP_DIR/.git" && "$(stat -c %U "$APP_DIR/.git")" != "$APP_USER" ]]; then
        log "Transferring checkout to ${APP_USER}:www-data"
        chown -R "${APP_USER}:www-data" "$APP_DIR"
        chmod -R ug+rX "$APP_DIR"
    fi
}

credentials_present() {
    local key
    for key in "$@"; do
        grep -Eq "^${key}=[\"']?[a-zA-Z0-9_-]+" "$APP_DIR/.env" || return 1
    done
}

deploy_laravel_app() {
    log "Installing PHP dependencies and bootstrapping Laravel"
    run_as_app_user composer install --no-dev --optimize-autoloader --no-interaction --no-progress

    local env_file="$APP_DIR/.env"
    if [[ ! -f "$env_file" ]]; then
        install -o "$APP_USER" -g www-data -m 640 "$APP_DIR/.env.example" "$env_file"
    fi
    if [[ ! -f "$APP_DIR/database/database.sqlite" ]]; then
        run_as_app_user touch database/database.sqlite
        chmod 664 "$APP_DIR/database/database.sqlite"
    fi

    if [[ -f "$APP_DIR/bootstrap/cache/config.php" ]]; then
        run_as_app_user php artisan config:clear
    fi
    if ! grep -Eq '^APP_KEY=.+$' "$env_file"; then
        run_as_app_user php artisan key:generate --force
    fi
    # Let the Artisan commands handle missing, empty or nonstandard values.
    if ! credentials_present REVERB_APP_ID REVERB_APP_KEY REVERB_APP_SECRET; then
        run_as_app_user php artisan reverb:configure
    fi
    if ! credentials_present VAPID_PUBLIC_KEY VAPID_PRIVATE_KEY; then
        run_as_app_user php artisan webpush:configure
    fi
    run_as_app_user php artisan migrate --force
    [[ -L "$APP_DIR/public/storage" ]] || run_as_app_user php artisan storage:link
    local has_users
    has_users="$(sqlite3 "$APP_DIR/database/database.sqlite" 'SELECT EXISTS(SELECT 1 FROM users);')"
    if [[ "$has_users" == 0 ]]; then
        run_as_app_user php artisan db:seed --force
    fi
}

configure_production_env() {
    log "Writing production .env values for ${DOMAIN}"
    {
        cat <<EOF
APP_ENV=production
APP_DEBUG=false
APP_URL=https://${DOMAIN}
REVERB_HOST=${DOMAIN}
REVERB_PORT=443
REVERB_SCHEME=https
REVERB_SERVER_HOST=127.0.0.1
REVERB_SERVER_PORT=8081
REVERB_SERVER_SCHEME=http
EOF
        # Seed optional production settings once. Never overwrite existing B2 credentials.
        local setting
        for setting in B2_BACKUPS_ENABLED=false B2_REGION= B2_BUCKET= B2_KEY_ID= B2_APPLICATION_KEY= B2_PREFIX=alexbbq; do
            if ! grep -Eq "^[[:space:]]*(export[[:space:]]+)?${setting%%=*}[[:space:]]*=" "$APP_DIR/.env"; then
                printf '%s\n' "$setting"
            fi
        done
        if [[ "$HOSTING_MODE" == tunnel ]]; then
            # Clear existing DDNS credentials without adding keys to new tunnel installs.
            awk -F= '/^CLOUDFLARE_(API_TOKEN|ZONE_ID|DNS_RECORD)=/ { print $1 "=" }' "$APP_DIR/.env"
        elif [[ "$SKIP_DDNS" == 1 ]]; then
            printf 'CLOUDFLARE_API_TOKEN=%s\n' "$CLOUDFLARE_API_TOKEN"
        else
            printf 'CLOUDFLARE_API_TOKEN=%s\nCLOUDFLARE_ZONE_ID=%s\nCLOUDFLARE_DNS_RECORD=%s\n' \
                "$CLOUDFLARE_API_TOKEN" "$CLOUDFLARE_ZONE_ID" "$CLOUDFLARE_DNS_RECORD"
        fi
    } | update_env "$APP_DIR/.env"

    run_as_app_user php artisan config:cache
    run_as_app_user php artisan pwa:generate
}

fix_laravel_permissions() {
    log "Sharing Laravel runtime files between $APP_USER and www-data"
    local paths=("$APP_DIR/storage/logs" "$APP_DIR/storage/framework" "$APP_DIR/bootstrap/cache")
    local directory="$APP_DIR/database" db="$APP_DIR/database/database.sqlite"
    local defaults="d:u:$APP_USER:rwx,d:g:www-data:rwx,d:o::---"
    # Named ACLs apply to existing SSH sessions and survive log rotation via inheritance.
    find "${paths[@]}" \
        -type d -exec setfacl -m "u:$APP_USER:rwx,g:www-data:rwx,$defaults" {} + -o \
        -type f -exec setfacl -m "u:$APP_USER:rw,g:www-data:rw" {} +

    # Keep the public uploads and Laravel storage writable. Private scheduled
    # backups belong to the app owner and must not be opened up on reruns.
    find "$APP_DIR/storage" \
        \( -path "$APP_DIR/storage/app/backups" -o -path "$APP_DIR/storage/app/backup-temp" \) -prune -o \
        \( \( ! -group www-data -exec chgrp -h www-data {} + \) , \
           \( -type d ! -perm -2770 -exec chmod ug+rwx,g+s {} + \) , \
           \( -type f ! -perm -660 -exec chmod ug+rw {} + \) \)

    chown "${APP_USER}:www-data" "$directory"
    chmod 2775 "$directory"
    setfacl -m "$defaults" "$directory"
    # SQLite can leave these files owned by either PHP-FPM or the CLI.
    find "$directory" -maxdepth 1 -type f \( -name database.sqlite -o -name database.sqlite-wal \
        -o -name database.sqlite-shm -o -name database.sqlite-journal \) \
        -exec setfacl -m "u:$APP_USER:rw,g:www-data:rw" {} +
    if [[ -f "$db" ]]; then
        chown "${APP_USER}:www-data" "$db"
        chmod 664 "$db"
    fi
    if [[ -f "$APP_DIR/.env" ]]; then
        chown "${APP_USER}:www-data" "$APP_DIR/.env"
        chmod 640 "$APP_DIR/.env"
    fi
}

build_maverick() {
    if [[ "$SKIP_MAVERICK" == "1" ]]; then
        log "Skipping Maverick daemon build (SKIP_MAVERICK=1)"
        return
    fi

    # Make cannot see changes to GPIO_BACKEND. Check the linked library too.
    local binary="$APP_DIR/maverick"
    if [[ ! -x "$binary" || "$APP_DIR/maverick.c" -nt "$binary" || "$APP_DIR/Makefile" -nt "$binary" ]] ||
        ! readelf -d "$binary" 2>/dev/null | grep -F "lib${GPIO_BACKEND}.so" >/dev/null; then
        log "Building Maverick with $GPIO_BACKEND"
        run_as_app_user make -B "GPIO_BACKEND=$GPIO_BACKEND" maverick
    fi

    install_maverick_sudoers
}

install_maverick_sudoers() {
    local sudoers_dest="/etc/sudoers.d/alexbbq-maverick" rules
    rules="$(sed "s|/var/www/alexbbq|${APP_DIR}|g" "$DIR/deploy/sudoers/maverick.example")"
    if ! printf '%s\n' "$rules" | cmp -s - "$sudoers_dest"; then
        printf '%s\n' "$rules" | visudo -cf -
        (umask 337; printf '%s\n' "$rules" > "$sudoers_dest")
    fi
    chmod 440 "$sudoers_dest"
    visudo -cq
}

render_caddyfile() {
    local port=8080
    if [[ "$1" == Caddyfile.tunnel ]]; then
        port="${CADDY_PORT:-8080}"
        valid_tunnel_port "$port" || die "Invalid Caddy port"
    fi
    sed \
        -e "s|:8080|:$port|g" \
        -e "s|/var/www/alexbbq|${APP_DIR}|g" \
        -e "s|bbq\.fiskkarta\.com|${DOMAIN}|g" \
        -e "s|php8\.4-fpm|php${PHP_VERSION}-fpm|g" \
        "$DIR/deploy/caddy/$1"
}

install_and_configure_caddy() {
    if [[ "$SKIP_CADDY" == "1" ]]; then
        log "Skipping Caddy (SKIP_CADDY=1)"
        return
    fi

    local template=Caddyfile.example
    local dropin=/etc/systemd/system/caddy.service.d/cloudflare.conf
    if [[ "$HOSTING_MODE" == tunnel ]]; then
        template=Caddyfile.tunnel
    elif [[ -n "${CADDY_CUSTOM_PATH:-}" || ! -x /usr/bin/caddy ]] ||
        ! systemctl cat caddy.service >/dev/null 2>&1 ||
        ! /usr/bin/caddy list-modules 2>/dev/null | grep -Fx dns.providers.cloudflare >/dev/null; then
        "$DIR/deploy/install-caddy-armv6.sh"
    fi

    log "Installing $template for ${DOMAIN}"
    local candidate
    candidate="$(mktemp)"
    render_caddyfile "$template" > "$candidate"
    if ! CLOUDFLARE_API_TOKEN="$CLOUDFLARE_API_TOKEN" caddy validate --adapter caddyfile --config "$candidate"; then
        rm -f "$candidate"
        die "Invalid Caddy configuration"
    fi
    if ! cmp -s "$candidate" /etc/caddy/Caddyfile; then
        install -o caddy -g caddy -m 644 "$candidate" /etc/caddy/Caddyfile
    fi
    rm -f "$candidate"

    if [[ "$HOSTING_MODE" == direct ]]; then
        mkdir -p /etc/systemd/system/caddy.service.d
        (umask 077; printf '[Service]\nEnvironment=CLOUDFLARE_API_TOKEN=%s\n' "$CLOUDFLARE_API_TOKEN" > "$dropin")
        chmod 600 "$dropin"
    elif [[ -f "$dropin" ]]; then
        # Retire only the two-line drop-in created by this installer.
        if awk 'NR == 1 {unit = ($0 == "[Service]")}
                NR == 2 {token = /^Environment=CLOUDFLARE_API_TOKEN=/}
                END {exit !(NR == 2 && unit && token)}' "$dropin"; then
            rm -f "$dropin"
        else
            log "Custom $dropin retained. Review it for unused credentials."
        fi
    fi
    # systemctl enable also reloads unit definitions, including the token drop-in.
    systemctl enable caddy
    systemctl restart caddy
}

install_backup_timer() {
    local units="${1:-/etc/systemd/system}"
    sed -e "s|@APP_DIR@|$APP_DIR|g" -e "s|@APP_USER@|$APP_USER|g" \
        "$DIR/deploy/systemd/alexbbq-backup.service" > "$units/alexbbq-backup.service"
    install -m 644 "$DIR/deploy/systemd/alexbbq-backup.timer" "$units/alexbbq-backup.timer"
    systemctl daemon-reload
    systemctl enable --now alexbbq-backup.timer
    log "Daily backup timer enabled for 03:00 local time"
}

enable_php_fpm() {
    log "Enabling PHP-FPM"
    systemctl is-enabled --quiet "php${PHP_VERSION}-fpm" || systemctl enable "php${PHP_VERSION}-fpm"
    systemctl restart "php${PHP_VERSION}-fpm"
}

remove_ddns_job() {
    command -v crontab >/dev/null || return 0
    local jobs filtered errors message
    errors="$(mktemp)"
    if ! jobs="$(sudo -u "$APP_USER" env LC_ALL=C crontab -l 2>"$errors")"; then
        message="$(cat "$errors")"
        rm -f "$errors"
        [[ "$message" == "no crontab for "* ]] && return 0
        die "Cannot check DDNS cron for $APP_USER: $message"
    fi
    rm -f "$errors"
    filtered="$(awk -v script="$APP_DIR/cloudflare-ddns.sh" '
        NF == 6 && $1 !~ /^#/ && $6 == script {next}
        {print}
    ' <<< "$jobs")"
    if [[ "$jobs" != "$filtered" ]]; then
        log "Removing the DDNS job for this checkout ($APP_USER)"
        printf '%s\n' "$filtered" | sudo -u "$APP_USER" crontab -
    fi
}

install_cloudflare_ddns() {
    if [[ "$HOSTING_MODE" == tunnel ]]; then
        remove_ddns_job
        return
    fi
    if [[ "$SKIP_DDNS" == "1" ]]; then
        log "Skipping Cloudflare DDNS (SKIP_DDNS=1)"
        return
    fi

    log "Installing Cloudflare DDNS cron"
    DDNS_ENV_CONFIGURED=1 APP_DIR="$APP_DIR" APP_USER="$APP_USER" DOMAIN="$DOMAIN" \
        CLOUDFLARE_API_TOKEN="$CLOUDFLARE_API_TOKEN" \
        CLOUDFLARE_ZONE_ID="$CLOUDFLARE_ZONE_ID" \
        CLOUDFLARE_DNS_RECORD="${CLOUDFLARE_DNS_RECORD:-$DOMAIN}" \
        "$DIR/deploy/install-cloudflare-ddns.sh"
}

print_summary() {
    cat <<EOF

================================================================
Alex BBQ production install complete.

App:     ${APP_DIR}
Domain:  https://${DOMAIN}

Services:
  sudo systemctl status caddy
  sudo systemctl status php${PHP_VERSION}-fpm
  sudo systemctl status reverb

EOF
    if [[ "$HOSTING_MODE" == tunnel ]]; then
        echo "Cloudflare Tunnel enabled. No DDNS or router port forwarding required."
        if [[ "$SKIP_CADDY" != 1 ]]; then
            echo "Published application: $DOMAIN -> http://127.0.0.1:${CADDY_PORT} (preserve Host)"
            echo "Verify locally: curl -i -H 'Host: $DOMAIN' http://127.0.0.1:${CADDY_PORT}/up"
        fi
        echo "In Cloudflare DNS > Records, manually create a proxied CNAME for $DOMAIN."
        echo "Target: <TUNNEL-UUID>.cfargotunnel.com (use the Tunnel ID). TTL: Auto."
        echo "Keep the existing record if it already matches."
        systemctl is-active --quiet cloudflared || log "Check cloudflared. Its systemd service is inactive."
    else
        if [[ "$SKIP_DDNS" != 1 ]]; then
            echo "DDNS runs every 5 minutes as $APP_USER."
        fi
        if [[ "$SKIP_CADDY" != 1 ]]; then
            echo "Upgrade Caddy with sudo ./deploy/install-caddy-armv6.sh"
        fi
    fi
    cat <<EOF
Verify after routing and DNS are configured:
  ./deploy/verify-reverb.sh
  curl -I https://${DOMAIN}/up

Never use 'caddy start' — use systemctl only.
================================================================
EOF
}

main() {
    require_root
    log "Pi production install (hosting mode: $HOSTING_MODE)"
    prompt_missing_vars
    [[ -d "$APP_DIR" ]] || die "App directory not found: ${APP_DIR}"

    id "$APP_USER" >/dev/null 2>&1 || die "Set APP_USER to an existing local account"
    [[ -f "$APP_DIR/public/build/manifest.json" ]] || die "Missing public/build/manifest.json — pull the committed assets before installing"
    install_system_packages
    if [[ "$HOSTING_MODE" == tunnel && "$SKIP_CADDY" != 1 ]]; then
        CADDY_PORT="$(select_tunnel_port /etc/caddy/Caddyfile "$CADDY_PORT")" || die "Cannot select a Caddy port"
        log "Tunnel origin for $DOMAIN is http://127.0.0.1:$CADDY_PORT"
    fi
    install_tunnel_connector
    install_composer
    fix_app_ownership
    fix_laravel_permissions
    deploy_laravel_app
    configure_production_env
    build_maverick
    enable_php_fpm
    APP_DIR="$APP_DIR" "$DIR/deploy/install-reverb-service.sh"
    install_and_configure_caddy
    install_cloudflare_ddns
    install_backup_timer
    print_summary
}

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
    main "$@"
fi
