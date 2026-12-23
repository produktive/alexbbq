# dpkg describes userspace. A 64-bit kernel can run a 32-bit Raspberry Pi OS.
caddy_platform() {
    case "$1:$2" in
        arm64:*) echo 'arch=arm64' ;;
        armhf:armv6*|armel:*) echo 'arch=arm&arm=6' ;;
        armhf:armv7*|armhf:armv8*|armhf:aarch64) echo 'arch=arm&arm=7' ;;
        *) echo "Unsupported Raspberry Pi architecture ($1, $2)" >&2; return 1 ;;
    esac
}
