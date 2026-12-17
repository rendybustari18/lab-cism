#!/bin/sh
set -eu

cd "$(dirname "$0")/.."

command -v docker >/dev/null 2>&1 || { printf '%s\n' 'Docker is required.' >&2; exit 1; }
command -v openssl >/dev/null 2>&1 || { printf '%s\n' 'OpenSSL is required.' >&2; exit 1; }

docker build --quiet -f backend/Dockerfile.test -t cism-security-tests:local backend >/dev/null

APP_KEY="base64:$(openssl rand -base64 32 | tr -d '\n')"
export APP_KEY
docker run --rm \
  --env APP_KEY \
  --env APP_ENV=testing \
  --env DB_CONNECTION=sqlite \
  --env DB_DATABASE=:memory: \
  --env CACHE_STORE=array \
  --env SESSION_DRIVER=array \
  cism-security-tests:local php artisan test
test_status=$?
unset APP_KEY
exit "$test_status"
