#!/bin/sh
set -eu

: "${LAB_DB_DATABASE:?LAB_DB_DATABASE must be configured}"
: "${LAB_DB_USERNAME:?LAB_DB_USERNAME must be configured}"
: "${LAB_DB_PASSWORD:?LAB_DB_PASSWORD must be configured}"

psql --set=ON_ERROR_STOP=1 \
  --username "$POSTGRES_USER" \
  --dbname "$POSTGRES_DB" \
  --set=lab_database="$LAB_DB_DATABASE" \
  --set=lab_user="$LAB_DB_USERNAME" \
  --set=lab_password="$LAB_DB_PASSWORD" <<'SQL'
CREATE ROLE :"lab_user" LOGIN PASSWORD :'lab_password' NOSUPERUSER NOCREATEDB NOCREATEROLE;
CREATE DATABASE :"lab_database" OWNER :"lab_user";
SQL
