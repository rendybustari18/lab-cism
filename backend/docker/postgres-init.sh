#!/bin/sh
# Creates the isolated training database/role. Password comes from LAB_DB_PASSWORD (never hard-coded).
set -e
psql -v ON_ERROR_STOP=1 -v labpw="$LAB_DB_PASSWORD" --username "$POSTGRES_USER" --dbname postgres <<'SQL'
CREATE ROLE cism_lab LOGIN PASSWORD :'labpw' NOSUPERUSER NOCREATEDB NOCREATEROLE;
CREATE DATABASE cism_training OWNER cism_lab;
SQL
