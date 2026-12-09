#!/usr/bin/env bash
# Usage: scripts/wp-api.sh GET  /wp/v2/pages?per_page=5
#        scripts/wp-api.sh POST /wp/v2/pages/123 '{"meta":{"rank_math_description":"..."}}'
set -euo pipefail
cd "$(dirname "$0")/.."
[ -f .env ] || { echo "Missing .env — copy .env.example and fill it in." >&2; exit 1; }
# Parse .env without sourcing it (values may contain unquoted spaces).
env_get() { grep -E "^$1=" .env | tail -1 | cut -d= -f2- | sed -E 's/^["\x27](.*)["\x27]$/\1/'; }
WP_URL="$(env_get WP_URL)"; WP_USER="$(env_get WP_USER)"; WP_APP_PASSWORD="$(env_get WP_APP_PASSWORD)"
method="${1:?method}"; path="${2:?path}"; body="${3:-}"
args=(-sS -X "$method" -u "$WP_USER:$WP_APP_PASSWORD" -H "Content-Type: application/json")
[ -n "$body" ] && args+=(--data "$body")
curl "${args[@]}" "$WP_URL/wp-json$path"
