#!/usr/bin/env bash
# Deploy the latest code on the server: bash docker/prod/deploy.sh
# Order matters: database first, then migrations, then the app, and only then the workers restart on new code.
set -euo pipefail
cd "$(dirname "$0")/../.."

[ -f .env.production ] || { echo "Missing .env.production (copy .env.production.example and fill it in)." >&2; exit 1; }

compose() { docker compose --env-file .env.production -f compose.prod.yaml "$@"; }

git pull --ff-only
compose build
compose up -d --wait pgsql redis
compose run --rm --no-deps app php artisan migrate --force
compose up -d --remove-orphans
compose exec -T -u www-data app php artisan queue:restart
docker image prune -f >/dev/null
compose ps
