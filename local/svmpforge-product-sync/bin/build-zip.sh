#!/usr/bin/env bash
# Build the installable plugin zip: dist/svmpforge-product-sync-<version>.zip
#
# The plugin has no runtime Composer dependencies (src/autoload.php), so the zip holds only the
# plugin's own files: no vendor/, tests, dev tools or CI configuration.
#
# Usage: bin/build-zip.sh [output-dir]
set -euo pipefail

PLUGIN_DIR="$(cd "$(dirname "$0")/.." && pwd)"
OUT="${1:-$PLUGIN_DIR/dist}"
VERSION=$(sed -n "s/^define( 'SVMP_VERSION', '\(.*\)' );$/\1/p" "$PLUGIN_DIR/svmpforge-product-sync.php")
[ -n "$VERSION" ] || { echo "Could not read SVMP_VERSION" >&2; exit 1; }
HEADER=$(sed -n 's/^ \* Version: *//p' "$PLUGIN_DIR/svmpforge-product-sync.php")
[ "$HEADER" = "$VERSION" ] || { echo "Version header ($HEADER) and SVMP_VERSION ($VERSION) differ" >&2; exit 1; }

STAGE=$(mktemp -d)
trap 'rm -rf "$STAGE"' EXIT
mkdir -p "$STAGE/svmpforge-product-sync" "$OUT"
cp -R "$PLUGIN_DIR/src" "$PLUGIN_DIR/assets" "$PLUGIN_DIR/svmpforge-product-sync.php" "$PLUGIN_DIR/uninstall.php" "$PLUGIN_DIR/readme.txt" "$STAGE/svmpforge-product-sync/"
[ -d "$PLUGIN_DIR/languages" ] && cp -R "$PLUGIN_DIR/languages" "$STAGE/svmpforge-product-sync/"
# The local-HTTP helper for test sites (see docs/testing/beta-testing-guide.md); inert unless installed as a must-use plugin.
mkdir -p "$STAGE/svmpforge-product-sync/dev"
cp "$PLUGIN_DIR/dev/e2e/svmp-e2e.php" "$STAGE/svmpforge-product-sync/dev/local-http-mu-plugin.php"

ZIP="$OUT/svmpforge-product-sync-$VERSION.zip"
rm -f "$ZIP"
( cd "$STAGE" && zip -qr -X "$ZIP" svmpforge-product-sync )
( cd "$OUT" && sha256sum "$(basename "$ZIP")" > "$(basename "$ZIP").sha256" )
echo "$ZIP"
