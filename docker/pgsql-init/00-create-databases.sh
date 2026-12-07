#!/bin/bash
# Inicialización de las BD de integración (docker-entrypoint-initdb.d).
# POSTGRES_DB (dm_api) ya existe; se crean master y destino y se carga el fixture.
set -e
psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d postgres <<SQL
CREATE DATABASE dm_master;
CREATE DATABASE dm_destination;
SQL
psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d dm_master      -f /docker-entrypoint-initdb.d/01-schema.sql
psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d dm_master      -f /docker-entrypoint-initdb.d/02-master-seed.sql
psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d dm_destination -f /docker-entrypoint-initdb.d/01-schema.sql
