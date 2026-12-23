#!/bin/bash
# Legacy backend for systems without libgpiod 2.
set -euo pipefail

[[ "$(id -u)" == 0 ]] || { echo "Run as root: sudo $0" >&2; exit 1; }
PIGPIO_VERSION="${PIGPIO_VERSION:-79}"
build_dir="$(mktemp -d)"
trap 'rm -rf "$build_dir"' EXIT

# Check the same headers, linker and runtime loader as Maverick, without
# initializing hardware or disturbing an active receiver.
pigpio_installed() {
    gcc -x c - -o "$build_dir/probe" -lpigpio -lrt -pthread <<'C' && "$build_dir/probe"
#include <pigpio.h>
int main(void) { return gpioVersion() != PIGPIO_VERSION; }
C
}

if [[ "${FORCE_PIGPIO_BUILD:-0}" != 1 ]]; then
    if pigpio_installed 2>/dev/null; then
        echo "==> pigpio compile and runtime checks passed"
        exit 0
    fi
    apt-get install -y gcc libc6-dev
    if apt-get install -y libpigpio-dev && pigpio_installed; then
        exit 0
    fi
fi

echo "==> Building libpigpio v${PIGPIO_VERSION}"
apt-get install -y gcc libc6-dev make curl ca-certificates
curl -fsSL --retry 3 "https://github.com/joan2937/pigpio/archive/refs/tags/v${PIGPIO_VERSION}.tar.gz" -o "$build_dir/source.tar.gz"
tar -xzf "$build_dir/source.tar.gz" -C "$build_dir" --strip-components=1
(
    cd "$build_dir"
    # Upstream make install also tries to install Python bindings globally.
    make -j"${PIGPIO_BUILD_JOBS:-$(nproc 2>/dev/null || echo 1)}" libpigpio.so
    install -Dm644 pigpio.h /usr/local/include/pigpio.h
    install -Dm755 libpigpio.so.1 /usr/local/lib/libpigpio.so.1
    ln -sfn libpigpio.so.1 /usr/local/lib/libpigpio.so
)
ldconfig
pigpio_installed || { echo "pigpio compile or runtime check failed" >&2; exit 1; }
