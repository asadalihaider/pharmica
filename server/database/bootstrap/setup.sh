#!/usr/bin/env bash
# Creates the owner and application roles (if missing) and one database, as a PostgreSQL superuser.
#
# Usage: database/bootstrap/setup.sh <database> [--recreate]
#
# Environment:
#   PGSUPER_URL               superuser connection URL ending in /<any database>
#                             (default postgresql:///postgres, the local socket as the current OS user)
#   PHARMICA_OWNER_PASSWORD   password for pharmica_owner (required)
#   PHARMICA_APP_PASSWORD     password for pharmica_app (required)
#   PSQL                      psql binary (default: psql on PATH, then Homebrew postgresql@18)
set -euo pipefail

db=${1:?usage: setup.sh <database> [--recreate]}
recreate=false
[[ "${2:-}" == "--recreate" ]] && recreate=true

: "${PHARMICA_OWNER_PASSWORD:?PHARMICA_OWNER_PASSWORD is required}"
: "${PHARMICA_APP_PASSWORD:?PHARMICA_APP_PASSWORD is required}"

psql_bin=${PSQL:-$(command -v psql || command -v psql-18 || echo /opt/homebrew/opt/postgresql@18/bin/psql)}
super=${PGSUPER_URL:-postgresql:///postgres}

"$psql_bin" "$super" --quiet --no-psqlrc \
  -v db="$db" -v recreate="$recreate" \
  -v owner_password="$PHARMICA_OWNER_PASSWORD" -v app_password="$PHARMICA_APP_PASSWORD" \
  -f "$(dirname "$0")/roles.sql"
