#!/usr/bin/env bash
set -e

cd "$(dirname "$0")"
export PATH="/opt/homebrew/bin:/usr/local/bin:$PATH"

PORT="${PORT:-8080}"

if ! command -v php >/dev/null 2>&1; then
    echo "შეცდომა: PHP ვერ მოიძებნა სისტემაში. დააყენეთ: brew install php"
    exit 1
fi

LAN_IP=$(ipconfig getifaddr en0 2>/dev/null || ipconfig getifaddr en1 2>/dev/null || echo "localhost")

echo "============================================================"
echo "  სკოლა ევრო-2000 — ინვენტარის მართვის პორტალი"
echo "============================================================"
echo "  ლოკალური ბმული:      http://localhost:${PORT}"
echo "  ქსელური (Wi-Fi):     http://${LAN_IP}:${PORT}"
echo "  ნაგულისხმევი შესვლა:  admin / euro2000"
echo "  გასათიშად დააჭირეთ:   Ctrl + C"
echo "============================================================"

exec php -d upload_max_filesize=32M -d post_max_size=32M -S "0.0.0.0:${PORT}"
