#!/bin/bash
set -euo pipefail

DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
APP_DIR="${APP_DIR:-$DIR}"
SERVICE_NAME="${SERVICE_NAME:-reverb.service}"
UNIT_SRC="$DIR/deploy/systemd/reverb.service"
UNIT_DEST="/etc/systemd/system/$SERVICE_NAME"

if [[ "$(id -u)" -ne 0 ]]; then
    echo "Run as root: sudo $0" >&2
    exit 1
fi

if [[ ! -f "$UNIT_SRC" ]]; then
    echo "Missing unit file: $UNIT_SRC" >&2
    exit 1
fi

unit="$(sed "s|@APP_DIR@|$APP_DIR|g" "$UNIT_SRC")"
if ! printf '%s\n' "$unit" | cmp -s - "$UNIT_DEST"; then
    printf '%s\n' "$unit" > "$UNIT_DEST"
    chmod 644 "$UNIT_DEST"
    systemctl daemon-reload
fi

systemctl is-enabled --quiet "$SERVICE_NAME" || systemctl enable "$SERVICE_NAME"
# Restart even with an unchanged unit to pick up deployed PHP and cached config.
systemctl restart "$SERVICE_NAME"
systemctl is-active --quiet "$SERVICE_NAME"
echo "Started $SERVICE_NAME (app dir: $APP_DIR)"
