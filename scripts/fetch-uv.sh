#!/usr/bin/env bash
# Download official standalone `uv` binaries for macOS (arm64) and Windows (amd64)
# into resources/<platform>/bin/ so `myphp build` bundles them per platform.
set -euo pipefail

UV_VERSION="${UV_VERSION:-0.6.14}"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

download_darwin_arm64() {
    local dst="$ROOT/resources/darwin-arm64/bin"
    mkdir -p "$dst"
    echo "Fetching uv ${UV_VERSION} for macOS arm64..."
    curl -fSL "https://github.com/astral-sh/uv/releases/download/${UV_VERSION}/uv-aarch64-apple-darwin.tar.gz" -o "$TMP/uv-darwin.tar.gz"
    tar -xzf "$TMP/uv-darwin.tar.gz" -C "$TMP"
    cp "$TMP/uv-aarch64-apple-darwin/uv" "$dst/uv"
    chmod 755 "$dst/uv"
    ls -lh "$dst/uv"
}

download_windows_amd64() {
    local dst="$ROOT/resources/windows-amd64/bin"
    mkdir -p "$dst"
    echo "Fetching uv ${UV_VERSION} for Windows amd64..."
    curl -fSL "https://github.com/astral-sh/uv/releases/download/${UV_VERSION}/uv-x86_64-pc-windows-msvc.zip" -o "$TMP/uv-win.zip"
    unzip -qo "$TMP/uv-win.zip" -d "$TMP/uv-win"
    cp "$TMP/uv-win/uv.exe" "$dst/uv.exe"
    ls -lh "$dst/uv.exe"
}

case "${1:-all}" in
    macos|darwin) download_darwin_arm64 ;;
    windows|win)  download_windows_amd64 ;;
    all)
        download_darwin_arm64
        download_windows_amd64
        ;;
    *)
        echo "Usage: $0 [macos|windows|all]" >&2
        exit 1
        ;;
esac
echo "Done. Platform resources ready for 'myphp build'."