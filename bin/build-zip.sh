#!/usr/bin/env bash
# Builds dist/coolpay.ocmod.zip, installable from the OpenCart admin (Extensions > Installer > Upload). The zip
# bundles the CoolPay PHP library in system/library/vendor/.
#
# Usage: bin/build-zip.sh
# Env:   PHP (default php), COMPOSER_BIN (composer or a path to composer.phar; default composer),
#        COOLPAY_PHP_DIR (the coolpay-php checkout; default ../coolpay-php)
#
# The coolpay-php commit to bundle is pinned in coolpay-php.commit. The library files are taken from exactly that
# commit with git archive, never from the working tree, so a rebuild can never ship different library code by
# accident; the checkout may be at a later commit, but it must contain the pinned one, or the build stops. To move to
# a new library release, update coolpay-php.commit in its own commit (and run the tests against it).
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/.." && pwd)
PHP=${PHP:-php}
COMPOSER_BIN=${COMPOSER_BIN:-composer}
SDK_DIR=$(cd "${COOLPAY_PHP_DIR:-$ROOT/../coolpay-php}" && pwd)
SDK_PIN=$(tr -d ' \t\r\n' < "$ROOT/coolpay-php.commit")
if [[ ! $SDK_PIN =~ ^[0-9a-f]{40}$ ]]; then
  echo "coolpay-php.commit must hold a full 40-character commit id" >&2
  exit 1
fi
if ! git -C "$SDK_DIR" cat-file -e "$SDK_PIN^{commit}" 2>/dev/null; then
  echo "$SDK_DIR does not contain the pinned coolpay-php commit $SDK_PIN (coolpay-php.commit). Fetch it first." >&2
  exit 1
fi
SDK_VERSION=$(git -C "$SDK_DIR" show "$SDK_PIN:src/Client.php" | sed -n "s/.*public const VERSION = '\([^']*\)'.*/\1/p")
VERSION=$("$PHP" -r 'echo json_decode(file_get_contents($argv[1]), true)["version"];' "$ROOT/install.json")
BUILD=$ROOT/build
STAGE=$BUILD/coolpay
OUT=$ROOT/dist/coolpay.ocmod.zip

composer() {
  if [[ $COMPOSER_BIN == *.phar ]]; then "$PHP" "$COMPOSER_BIN" "$@"; else "$COMPOSER_BIN" "$@"; fi
}

rm -rf "$BUILD"
mkdir -p "$STAGE" "$BUILD/sdk" "$ROOT/dist"

# The library as released: its committed files without tests and dev configuration (export-ignore).
git -C "$SDK_DIR" archive --format=tar "$SDK_PIN" | tar -x -C "$BUILD/sdk"

# The extension files (only what the shop needs; tests, e2e, and tooling stay out).
cd "$ROOT"
cp -R install.json admin catalog system LICENSE README.md CHANGELOG.md composer.json "$STAGE/"

# Production dependencies only, in system/library/vendor, the library copied (not symlinked) from the export.
cd "$STAGE"
"$PHP" -r '
  $file = $argv[1];
  $json = json_decode(file_get_contents($file), true);
  $json["repositories"] = [["type" => "path", "url" => $argv[2], "options" => ["symlink" => false, "versions" => ["coolpay-id/coolpay-php" => $argv[3]]]]];
  $json["config"]["vendor-dir"] = "system/library/vendor";
  file_put_contents($file, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
' "$STAGE/composer.json" "$BUILD/sdk" "$SDK_VERSION"
composer install --no-dev --optimize-autoloader --classmap-authoritative --no-interaction --no-progress --quiet
rm -f "$STAGE/composer.json" "$STAGE/composer.lock"

# The shipped library files must be exactly those of the pinned commit.
BUNDLED="$STAGE/system/library/vendor/coolpay-id/coolpay-php"
test -f "$BUNDLED/src/Internal/SecretStore.php"
for part in src init.php LICENSE; do
  if ! diff -r "$BUILD/sdk/$part" "$BUNDLED/$part" > /dev/null; then
    echo "The bundled coolpay-php $part differs from commit $SDK_PIN." >&2
    exit 1
  fi
done

rm -f "$OUT"
"$PHP" "$ROOT/bin/make-zip.php" "$STAGE" "$OUT"
rm -rf "$BUILD"
echo "built $OUT ($(du -h "$OUT" | cut -f1)), extension $VERSION, coolpay-php $SDK_VERSION, pinned commit $SDK_PIN"
