#!/bin/bash
set -euo pipefail
cd "$(dirname "$0")/../.."
source deploy/change-domain.sh
dir="$(mktemp -d)"
trap 'rm -rf "$dir"' EXIT
sed 's/:8080/:8082/g' deploy/caddy/Caddyfile.tunnel > "$dir/Caddyfile"
cat > "$dir/.env" <<'EOF'
APP_URL=https://bbq.fiskkarta.com
APP_KEY=bbq.fiskkarta.com
REVERB_HOST=bbq.fiskkarta.com
REVERB_ALLOWED_ORIGINS="other.example.com,https://bbq.fiskkarta.com:443"
SESSION_DOMAIN=.bbq.fiskkarta.com
VAPID_SUBJECT="${APP_URL}"
EOF
stat() { echo pi; }
sudo() { echo "$*" >> "$dir/actions"; }
systemctl() {
    echo "$*" >> "$dir/actions"
    if [[ "$1" == restart ]] && grep -q 'REVERB_HOST=broken.example.com' .env; then return 1; fi
}
caddy() { [[ "$1" == validate ]]; }
curl() { [[ "$*" == *"Host: 2new.example.com"* && "$*" == *"http://127.0.0.1:8082/up"* ]]; }
run_change() { change_domain "$dir" "$dir/Caddyfile" "$dir/backups" "$1"; }
run_change 2new.example.com
grep -Fxq 'http://2new.example.com:8082 {' "$dir/Caddyfile"
grep -Fxq 'APP_URL=https://2new.example.com' "$dir/.env"
grep -Fxq 'REVERB_HOST=2new.example.com' "$dir/.env"
grep -Fxq 'SESSION_DOMAIN=.2new.example.com' "$dir/.env"
grep -Fxq 'APP_KEY=bbq.fiskkarta.com' "$dir/.env"
grep -Fxq 'VAPID_SUBJECT="${APP_URL}"' "$dir/.env"
grep -Fxq 'REVERB_ALLOWED_ORIGINS="other.example.com,https://2new.example.com:443"' "$dir/.env"
[[ $(grep -c 2new.example.com "$dir/Caddyfile") == 2 ]]
grep -q 'restart reverb.service' "$dir/actions"
run_change 2new.example.com
cp "$dir/.env" "$dir/expected"
cp "$dir/Caddyfile" "$dir/expected-caddy"
set +e
run_change 'bad/path'
invalid=$?
run_change failed.example.com
failed=$?
run_change broken.example.com
restart=$?
set -e
[[ $invalid != 0 && $failed != 0 && $restart != 0 ]]
cmp "$dir/expected" "$dir/.env"
cmp "$dir/expected-caddy" "$dir/Caddyfile"
echo 'Domain change tests passed'
