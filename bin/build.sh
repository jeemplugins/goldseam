#!/bin/sh
# Builds the release zip into dist/. Run from anywhere: sh bin/build.sh
# Needs PHP, zip, and the vendor/ folder (composer install --no-dev).
set -e
ROOT=$(cd "$(dirname "$0")/.." && pwd)
OUT="$ROOT/dist"
VER=$(sed -n "s/^ \* Version: *//p" "$ROOT/goldseam.php")
[ -d "$ROOT/vendor" ] || { echo "vendor/ is missing: run composer install --no-dev first" >&2; exit 1; }
rm -rf "$OUT/goldseam" "$OUT/goldseam-$VER.zip"
mkdir -p "$OUT/goldseam"
cd "$ROOT"
cp -a goldseam.php uninstall.php readme.txt README.md LICENSE composer.json assets config includes languages vendor "$OUT/goldseam/"
# The shipped composer.json lists dependencies only.
php -r '$f=$argv[1]; $d=json_decode(file_get_contents($f), true); unset($d["repositories"], $d["require-dev"], $d["config"]); file_put_contents($f, json_encode($d, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");' "$OUT/goldseam/composer.json"
cd "$OUT/goldseam/vendor"
# Development-only parts of the bundled libraries.
rm -rf dealerdirect bin
find . -depth -type d \( -iname tests -o -iname test -o -iname docs -o -iname doc -o -iname examples -o -iname .github \) -exec rm -rf {} +
find . -type f \( -name '*.inc' -o -name '*.fixed' -o -name '.*' -o -name '*.dist' -o -name '*.sh' -o -name '*.phar' -o -name '*.md' ! -iname 'license*' -o -name 'phpunit.xml*' -o -name 'composer.lock' \) -delete
find . -type d -empty -delete
cd "$OUT"
find goldseam -name '*.php' -print0 | xargs -0 -n 200 php -l > /dev/null
zip -qr "goldseam-$VER.zip" goldseam
echo "Built $OUT/goldseam-$VER.zip"
