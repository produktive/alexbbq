#!/usr/bin/env bash
set -euo pipefail
umask 077
cd "$(dirname "$0")/.."
mkdir -p storage/app/database-backups
file=$(mktemp storage/app/database-backups/production-XXXXXXXX)
trap 'rm -f "$file"' EXIT
ssh -T -- "${1:?Usage: bash deploy/pull-database.sh pi@zero.local}" 'bash -se' > "$file" <<'REMOTE'
umask 077
cd /var/www/alexbbq
snapshot=$(mktemp)
trap 'rm -f "$snapshot"' EXIT
sqlite3 -bail -readonly -cmd '.timeout 5000' database/database.sqlite ".backup $snapshot"
cat "$snapshot"
REMOTE
sqlite3 -bail "$file" "PRAGMA journal_mode=DELETE" >/dev/null
result=$(sqlite3 -bail -readonly "$file" "PRAGMA quick_check; SELECT count(*) FROM cooks")
[[ $result == ok$'\n'* ]]
php artisan bbq:bundle-images "$file" "$1" >&2
mv "$file" "$file.sqlite"
echo "$file.sqlite"
