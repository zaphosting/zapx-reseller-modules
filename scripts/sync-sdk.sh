#!/usr/bin/env bash
# Copies the PHP SDK (sdk/php) into the module bundles, so WHMCS and Paymenter installs need no Composer.
# Run after every SDK change; scripts/check.sh fails when a bundle is out of date.
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
targets=(
  "$root/whmcs/modules/servers/zapxreseller/lib/zapx-sdk"
  "$root/paymenter/extensions/Servers/ZapX/lib/zapx-sdk"
)
for target in "${targets[@]}"; do
  mkdir -p "$target/src"
  # Only our own generated copy is replaced (never a path outside the repository).
  case "$target" in "$root"/*) ;; *) echo "refusing to write outside the repo: $target" >&2; exit 1 ;; esac
  for stale in "$target"/src/*.php; do
    [ -e "$stale" ] || continue
    [ -e "$root/sdk/php/src/$(basename "$stale")" ] || echo "warning: $stale no longer exists in sdk/php/src, remove it by hand" >&2
  done
  cp "$root"/sdk/php/src/*.php "$target/src/"
  cp "$root/sdk/php/autoload.php" "$target/autoload.php"
  cp "$root/LICENSE" "$target/LICENSE"
  echo "synced $target"
done
