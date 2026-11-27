#!/usr/bin/env bash
set -e

cd "$(dirname "$0")"
export PATH="/opt/homebrew/bin:/usr/local/bin:$PATH"

OUT_ZIP="../euro2000-cpanel-ready.zip"

if [ -f "data/inventory.sqlite" ] && command -v sqlite3 >/dev/null 2>&1; then
    sqlite3 "data/inventory.sqlite" "PRAGMA wal_checkpoint(TRUNCATE);" >/dev/null 2>&1 || true
fi

rm -f "$OUT_ZIP"

zip -r "$OUT_ZIP" \
    .htaccess \
    index.php \
    api.php \
    config.php \
    lib/ \
    assets/ \
    data/.htaccess \
    data/seed_inventory.csv \
    data/inventory.sqlite \
    -x "*.DS_Store" "data/*.sqlite-wal" "data/*.sqlite-shm"

echo "✅ cPanel-ის არქივი მზად არის: $(cd .. && pwd)/euro2000-cpanel-ready.zip"
