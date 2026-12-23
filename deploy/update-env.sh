# Read KEY=value lines from stdin. Preserve comments and unmanaged settings.
# Keep secrets out of command arguments and avoid rewriting unchanged files.
update_env() (
    local file="$1" tmp
    [[ -f "$file" ]] || { echo "Missing $file" >&2; exit 1; }
    tmp="$(mktemp "$file.XXXXXX")"
    trap 'rm -f "$tmp"' EXIT
    awk -F= '
        FILENAME == "-" { keys[++n] = $1; values[$1] = $0; next }
        $1 in values { if (!seen[$1]++) print values[$1]; next }
        { print }
        END {
            for (i = 1; i <= n; i++)
                if (!(keys[i] in seen)) print values[keys[i]]
        }
    ' - "$file" > "$tmp"
    if ! cmp -s "$file" "$tmp"; then
        chown "${APP_USER}:www-data" "$tmp"
        chmod 640 "$tmp"
        mv -f "$tmp" "$file"
    fi
)
