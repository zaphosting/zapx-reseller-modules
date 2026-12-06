#!/usr/bin/env bash
# Lint + offline tests: php -l on every PHP file, SDK tests, bundle freshness.
# Uses the local php binary, or a php docker image when php is missing (PHP_IMAGE, default php:8.1-cli).
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
cd "$root"
if command -v php >/dev/null 2>&1; then
  PHP=(php)
else
  PHP=(docker run --rm -v "$root:/app" -w /app "${PHP_IMAGE:-php:8.1-cli}" php)
fi
status=0
while IFS= read -r -d '' file; do
  out="$("${PHP[@]}" -l "$file" 2>&1)" || { echo "$out"; status=1; }
done < <(find . -name '*.php' -not -path './.git/*' -not -path '*/vendor/*' -print0)
echo "php -l: $( [ $status -eq 0 ] && echo clean || echo FAILED )"
"${PHP[@]}" sdk/php/tests/run.php >/dev/null && echo "sdk tests: ok" || { echo "sdk tests: FAILED"; status=1; }
"${PHP[@]}" tests/whmcs_smoke.php >/dev/null && echo "whmcs smoke: ok" || { echo "whmcs smoke: FAILED"; status=1; }
for bundle in whmcs/modules/servers/zapxreseller/lib/zapx-sdk paymenter/extensions/Servers/ZapX/lib/zapx-sdk; do
  if ! diff -rq sdk/php/src "$bundle/src" >/dev/null || ! diff -q sdk/php/autoload.php "$bundle/autoload.php" >/dev/null; then
    echo "bundle out of date: $bundle (run scripts/sync-sdk.sh)"; status=1
  fi
done
exit $status
