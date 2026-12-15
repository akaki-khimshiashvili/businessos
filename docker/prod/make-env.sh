#!/usr/bin/env bash
# Creates .env.production from .env.production.example and fills in every secret that can be random:
#   bash docker/prod/make-env.sh
# It refuses to run if .env.production already exists, so it can never overwrite real passwords.
set -euo pipefail
cd "$(dirname "$0")/../.."

[ ! -e .env.production ] || { echo ".env.production already exists; not touching it." >&2; exit 1; }

cp .env.production.example .env.production
chmod 600 .env.production

fill() {
  sed -i "s|^$1=\$|$1=$2|" .env.production
}

fill APP_KEY "base64:$(openssl rand -base64 32)"
fill DB_PASSWORD "$(openssl rand -hex 24)"
fill REDIS_PASSWORD "$(openssl rand -hex 24)"
fill REVERB_APP_ID "$(shuf -i 100000-999999 -n 1)"
fill REVERB_APP_KEY "$(openssl rand -hex 16)"
fill REVERB_APP_SECRET "$(openssl rand -hex 32)"
fill HEALTH_STATUS_TOKEN "$(openssl rand -hex 16)"
fill META_WEBHOOK_VERIFY_TOKEN "$(openssl rand -hex 16)"

echo "Created .env.production with generated secrets. Still empty (fill with: nano .env.production):"
grep -E '^[A-Z_]+=$' .env.production || true
