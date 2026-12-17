#!/bin/sh
set -eu

if [ -e .env ]; then
  printf '%s\n' '.env already exists; refusing to overwrite it.' >&2
  exit 1
fi

if ! command -v openssl >/dev/null 2>&1; then
  printf '%s\n' 'openssl is required to generate local secrets.' >&2
  exit 1
fi

app_key=$(openssl rand -base64 32 | tr -d '\n')
db_password=$(openssl rand -hex 32)
lab_db_password=$(openssl rand -hex 32)
demo_password=$(openssl rand -hex 24)

umask 077
{
  printf 'APP_ENV=production\n'
  printf 'APP_KEY=base64:%s\n' "$app_key"
  printf 'APP_URL=http://localhost\n'
  printf 'DB_DATABASE=cism\n'
  printf 'DB_USERNAME=cism\n'
  printf 'DB_PASSWORD=%s\n' "$db_password"
  printf 'CISM_HTTP_PORT=8081\n'
  printf 'LAB_DB_DATABASE=cism_training\n'
  printf 'LAB_DB_USERNAME=cism_lab\n'
  printf 'LAB_DB_PASSWORD=%s\n' "$lab_db_password"
  printf 'DEMO_PASSWORD=%s\n' "$demo_password"
} > .env

unset app_key db_password lab_db_password demo_password
printf '%s\n' 'Created a permission-restricted local .env; secret values were not displayed.'
