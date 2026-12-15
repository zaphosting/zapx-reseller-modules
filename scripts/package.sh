#!/usr/bin/env bash
# Builds the release ZIPs into dist/: one per module (SDK bundled) plus the standalone SDK.
#   scripts/package.sh [version]   (default: version of the SDK client)
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
cd "$root"
version="${1:-$(sed -n "s/.*public const VERSION = '\([^']*\)'.*/\1/p" sdk/php/src/Client.php)}"
if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
  echo "working tree has uncommitted changes: commit first (the ZIPs are built from HEAD)" >&2; exit 1
fi
scripts/check.sh >/dev/null
out="$root/dist"
rm -rf "$out" && mkdir -p "$out"
stage="$(mktemp -d)"
# zip <dir> <archive>: deterministic order, no zip binary needed (python3).
zipdir() {
  python3 - "$1" "$2" <<'PY'
import os, sys, zipfile
src, dst = sys.argv[1], sys.argv[2]
with zipfile.ZipFile(dst, "w", zipfile.ZIP_DEFLATED) as z:
    for base, dirs, files in os.walk(src):
        dirs.sort()
        for name in sorted(files):
            path = os.path.join(base, name)
            z.write(path, os.path.relpath(path, src))
PY
}
trap 'rm -rf "$stage"' EXIT
# Only committed files go into the release (no local .env, logs or editor files).
src="$stage/src"
mkdir -p "$src" && git archive HEAD | tar -x -C "$src"

# WHMCS: unpack into the WHMCS root (modules/servers/zapxreseller).
mkdir -p "$stage/whmcs/modules/servers"
cp -r "$src/whmcs/modules/servers/zapxreseller" "$stage/whmcs/modules/servers/"
cp "$src/LICENSE" "$src/README.md" "$src/CHANGELOG.md" "$stage/whmcs/"
zipdir "$stage/whmcs" "$out/zapx-reseller-whmcs-$version.zip"

# Paymenter: unpack into the Paymenter root (extensions/Servers/ZapX).
mkdir -p "$stage/paymenter/extensions/Servers"
cp -r "$src/paymenter/extensions/Servers/ZapX" "$stage/paymenter/extensions/Servers/"
cp "$src/LICENSE" "$src/README.md" "$src/CHANGELOG.md" "$stage/paymenter/"
zipdir "$stage/paymenter" "$out/zapx-reseller-paymenter-$version.zip"

# SDK on its own.
mkdir -p "$stage/sdk/zapx-reseller-sdk"
cp -r "$src/sdk/php/src" "$src/sdk/php/autoload.php" "$src/sdk/php/composer.json" "$src/sdk/php/README.md" "$src/LICENSE" "$stage/sdk/zapx-reseller-sdk/"
zipdir "$stage/sdk" "$out/zapx-reseller-php-sdk-$version.zip"

(cd "$out" && sha256sum ./*.zip > SHA256SUMS)
ls -l "$out"
