#!/bin/bash
# Historical filename retained for existing installations.
set -euo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/caddy-platform.sh"
platform="$(caddy_platform "$(dpkg --print-architecture)" "$(uname -m)")"
CADDY_CUSTOM_URL="https://caddyserver.com/api/download?os=linux&${platform}&p=github.com/caddy-dns/cloudflare"

if [[ "$(id -u)" -ne 0 ]]; then
    echo "Run as root: sudo $0" >&2
    exit 1
fi

download_custom_caddy() {
    local dest="$1"
    local attempt

    for attempt in 1 2 3; do
        echo "==> Downloading ${platform} Caddy with Cloudflare DNS plugin (attempt ${attempt}/3, may take several minutes)"
        if curl -fSL --retry 3 --retry-delay 5 --connect-timeout 30 --max-time 900 \
            "$CADDY_CUSTOM_URL" -o "$dest"; then
            chmod +x "$dest"

            if head -c 20 "$dest" | grep -qi '<!DOCTYPE\|<html'; then
                echo "Warning: download returned HTML, not a binary (attempt ${attempt})" >&2
                rm -f "$dest"
                continue
            fi

            local size
            size="$(wc -c < "$dest" | tr -d '[:space:]')"
            if (( size < 1000000 )); then
                echo "Warning: download too small (${size} bytes), likely incomplete (attempt ${attempt})" >&2
                rm -f "$dest"
                continue
            fi

            if "$dest" version >/dev/null 2>&1; then
                return 0
            fi

            echo "Warning: binary failed to execute (attempt ${attempt}): $platform" >&2
            rm -f "$dest"
        else
            echo "Warning: curl download failed (attempt ${attempt})" >&2
        fi

        sleep 5
    done

    echo "Error: could not download a working ${platform} Caddy binary with Cloudflare DNS." >&2
    echo "Try manually on the Pi:" >&2
    echo "  curl -fSL '$CADDY_CUSTOM_URL' -o /tmp/caddy-test && chmod +x /tmp/caddy-test && /tmp/caddy-test version" >&2
    exit 1
}

tmpdir="$(mktemp -d)"
trap 'rm -rf "$tmpdir"' EXIT

if [[ -n "${CADDY_CUSTOM_PATH:-}" && -f "$CADDY_CUSTOM_PATH" ]]; then
    echo "==> Using pre-downloaded Caddy binary: ${CADDY_CUSTOM_PATH}"
    cp "$CADDY_CUSTOM_PATH" "${tmpdir}/caddy-custom"
    chmod +x "${tmpdir}/caddy-custom"
else
    download_custom_caddy "${tmpdir}/caddy-custom"
fi

echo "==> Verifying custom binary"
"${tmpdir}/caddy-custom" version
"${tmpdir}/caddy-custom" list-modules | grep -Fx dns.providers.cloudflare || {
    echo "Error: Cloudflare DNS module missing from custom binary" >&2
    exit 1
}

# Let apt select the native service package. Keep the plugin build across upgrades.
systemctl disable --now apache2 2>/dev/null || true
apt-get install -y caddy
systemctl stop caddy
if [[ -z "$(dpkg-divert --list /usr/bin/caddy)" ]]; then
    dpkg-divert --add --rename --divert /usr/bin/caddy.distrib /usr/bin/caddy
fi
install -m755 "${tmpdir}/caddy-custom" /usr/bin/caddy
systemctl daemon-reload

echo "==> Caddy installed:"
caddy version
caddy list-modules | grep -i cloudflare
echo
echo "Next: configure /etc/caddy/Caddyfile and Cloudflare token in"
echo "  /etc/systemd/system/caddy.service.d/cloudflare.conf"
echo "  (or run deploy/install-pi-production.sh / deploy/install-cloudflare-ddns.sh)"
echo "Then: sudo systemctl restart caddy"

if [[ ! -f /etc/systemd/system/caddy.service.d/cloudflare.conf ]]; then
    echo
    echo "WARNING: /etc/systemd/system/caddy.service.d/cloudflare.conf is missing." >&2
    echo "Caddy will fail to start with Cloudflare DNS TLS until you create it." >&2
fi
