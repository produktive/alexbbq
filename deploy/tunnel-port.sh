# The installed tunnel site is the source of truth across installs and renames.
installed_tunnel_port() {
    local file="$1" port
    [[ -r "$file" ]] && grep -Eq '^[[:space:]]*bind 127\.0\.0\.1$' "$file" || return 1
    port="$(sed -nE 's|^http://[a-zA-Z0-9.-]+:([0-9]+) \{$|\1|p' "$file")"
    valid_tunnel_port "$port" || return 1
    echo "$port"
}

valid_tunnel_port() {
    [[ "$1" =~ ^[1-9][0-9]{3,4}$ ]] && (( $1 >= 1024 && $1 <= 65535 && $1 != 8081 ))
}

select_tunnel_port() {
    local file="$1" requested="$2" previous pid sockets port busy
    previous="$(installed_tunnel_port "$file" || true)"
    pid="$(systemctl show --property=MainPID --value caddy.service)" || return 1
    sockets="$(ss -H -ltnp)" || return 1
    # Ignore only this Caddy service's existing loopback listener.
    busy="$(awk -v pid="$pid" -v old="$previous" '
        pid > 0 && $4 == "127.0.0.1:" old && index($0, "pid=" pid ",") { next }
        { sub(/^.*:/, "", $4); print $4 }
    ' <<< "$sockets")" || return 1

    if [[ -n "$requested" ]]; then
        valid_tunnel_port "$requested" || { echo "Use CADDY_PORT=1024..65535 except Reverb port 8081" >&2; return 1; }
        if grep -Fxq "$requested" <<< "$busy"; then
            echo "Requested Caddy port $requested is already in use" >&2
            return 1
        fi
        echo "$requested"
        return
    fi
    for port in "$previous" 8080 {8082..8180}; do
        if [[ -n "$port" ]] && ! grep -Fxq "$port" <<< "$busy"; then
            echo "$port"
            return
        fi
    done
    echo 'No free tunnel port found. Set CADDY_PORT explicitly.' >&2
    return 1
}
