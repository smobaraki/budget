#!/bin/sh
# Create docker/.env for the local Docker setup, from docker/.env.example, with
# a fresh APP_KEY and database password. Never overwrites an existing file:
# APP_KEY must not change once the app is in use.
#
#   docker/setup.sh
#   ENABLEBANKING_APP_ID=<uuid> ENABLEBANKING_KEY_FILE=/path/to/key.pem docker/setup.sh
#
# Secrets are written to docker/.env only (chmod 600), never printed.
set -eu

cd "$(dirname "$0")"

if [ -f .env ]; then
    echo "docker/.env already exists: kept as is (APP_KEY must never change)."
    exit 0
fi

command -v openssl >/dev/null || { echo "openssl is required." >&2; exit 1; }

if [ -n "${ENABLEBANKING_KEY_FILE:-}" ] && [ ! -r "$ENABLEBANKING_KEY_FILE" ]; then
    echo "Cannot read ENABLEBANKING_KEY_FILE ($ENABLEBANKING_KEY_FILE)." >&2
    exit 1
fi

umask 077

app_key="base64:$(openssl rand -base64 32)"
db_password="$(openssl rand -hex 24)"

sed \
    -e "s|^APP_KEY=.*|APP_KEY=${app_key}|" \
    -e "s|^DB_PASSWORD=.*|DB_PASSWORD=${db_password}|" \
    -e "s|^ENABLEBANKING_APP_ID=.*|ENABLEBANKING_APP_ID=${ENABLEBANKING_APP_ID:-}|" \
    -e "s|^ENABLEBANKING_KEY_FILE=.*|ENABLEBANKING_KEY_FILE=${ENABLEBANKING_KEY_FILE:-}|" \
    .env.example > .env

chmod 600 .env

echo "Created docker/.env with a new APP_KEY and database password."

if [ -z "${ENABLEBANKING_KEY_FILE:-}" ] || [ -z "${ENABLEBANKING_APP_ID:-}" ]; then
    echo "Fill in ENABLEBANKING_APP_ID and ENABLEBANKING_KEY_FILE in docker/.env before starting."
fi

echo "Then, from the repository root: docker compose up -d --build"
