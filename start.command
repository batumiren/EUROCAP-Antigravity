#!/usr/bin/env bash
cd "$(dirname "$0")"
export PATH="/opt/homebrew/bin:/usr/local/bin:$PATH"
PORT="${PORT:-8080}"

(sleep 1 && open "http://localhost:${PORT}") &
exec ./start.sh
