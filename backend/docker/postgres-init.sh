#!/bin/sh
# I-17, I-18: passwords come from the environment; the app gets its own non-superuser
# role that owns only the cism database, and each database admits only its own role.
set -eu
psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" \
  -v db="$POSTGRES_DB" -v app_pw="$CISM_APP_PASSWORD" -v lab_pw="$CISM_LAB_PASSWORD" <<'SQL'
CREATE ROLE cism_app LOGIN PASSWORD :'app_pw' NOSUPERUSER NOCREATEDB NOCREATEROLE;
ALTER DATABASE :"db" OWNER TO cism_app;
REVOKE CONNECT ON DATABASE :"db" FROM PUBLIC;
GRANT CONNECT ON DATABASE :"db" TO cism_app;
CREATE ROLE cism_lab LOGIN PASSWORD :'lab_pw' NOSUPERUSER NOCREATEDB NOCREATEROLE;
CREATE DATABASE cism_training OWNER cism_lab;
REVOKE CONNECT ON DATABASE cism_training FROM PUBLIC;
GRANT CONNECT ON DATABASE cism_training TO cism_lab;
SQL
