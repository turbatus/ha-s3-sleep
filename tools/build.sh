#!/bin/bash
# Build the installable .txz and .plg for a release.
# Usage: tools/build.sh [version]   (defaults to Version::VERSION)
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
NAME=ha-s3-sleep
VERSION="${1:-$(sed -n "s/.*VERSION = '\([^']*\)'.*/\1/p" "$ROOT/src/lib/Version.php" | head -1)}"

if [[ -z "$VERSION" ]]; then
    echo "Could not determine the plugin version." >&2
    exit 1
fi

TXZ="$NAME-package-$VERSION-x86_64-1.txz"
DIST="$ROOT/dist"
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT

rm -rf "$DIST"
mkdir -p "$DIST"
mkdir -p "$STAGE/root/install" "$STAGE/root/usr/local/emhttp/plugins/$NAME"

cp -R "$ROOT/src/." "$STAGE/root/usr/local/emhttp/plugins/$NAME/"

# Slackware package description (required by upgradepkg/removepkg).
cat > "$STAGE/root/install/slack-desc" <<EOF
$NAME: HA S3 sleep for Unraid 7.4+
$NAME:
$NAME: Sleep on an MQTT command, arm Wake-on-LAN, and optionally stop and
$NAME: restore VMs and Docker containers around suspend.
$NAME:
$NAME: Project: https://github.com/turbatus/ha-s3-sleep
$NAME:
EOF

chmod +x "$STAGE/root/usr/local/emhttp/plugins/$NAME/scripts/"* 2>/dev/null || true
chmod +x "$STAGE/root/usr/local/emhttp/plugins/$NAME/event/"* 2>/dev/null || true
chmod +x "$STAGE/root/usr/local/emhttp/plugins/$NAME/cli.php" 2>/dev/null || true

tar -C "$STAGE/root" -cJf "$DIST/$TXZ" .
SHA256="$(sha256sum "$DIST/$TXZ" | awk '{print $1}')"
TXZ_URL="https://github.com/turbatus/ha-s3-sleep/releases/download/$VERSION/$TXZ"

sed \
    -e "s|__VERSION__|$VERSION|g" \
    -e "s|__SHA256__|$SHA256|g" \
    -e "s|__TXZ_FILE__|$TXZ|g" \
    -e "s|__TXZ_URL__|$TXZ_URL|g" \
    "$ROOT/$NAME.plg.template" > "$DIST/$NAME.plg"

# The repository copy is what users install from raw.githubusercontent.com.
cp "$DIST/$NAME.plg" "$ROOT/$NAME.plg"

printf 'Built %s\nBuilt %s\nSHA256 %s\n' "$DIST/$TXZ" "$DIST/$NAME.plg" "$SHA256"
