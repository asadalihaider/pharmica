# Shared by the ops scripts (REC-2, REC-5; Q-208, Q-210). Sourced, not run.
#
# Settings come from the environment, or from the file named by PHARMICA_OPS_ENV (default
# /etc/pharmica/ops.env, see ops.env.example). pgBackRest reads PGBACKREST_CONFIG and
# PGBACKREST_STANZA itself.
set -euo pipefail

ops_env=${PHARMICA_OPS_ENV:-/etc/pharmica/ops.env}
if [[ -f "$ops_env" ]]; then
  set -a
  # shellcheck disable=SC1090
  source "$ops_env"
  set +a
fi

if [[ -z "${PG_BIN:-}" ]]; then
  if command -v pg_dump >/dev/null 2>&1; then
    PG_BIN=$(dirname "$(command -v pg_dump)")
  else
    PG_BIN=/opt/homebrew/opt/postgresql@18/bin
  fi
fi
export PGBACKREST_STANZA=${PGBACKREST_STANZA:-pharmica}
HOST_NAME=${HOST_NAME:-$(hostname -s)}

log() { printf '%s %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$*" >&2; }

# record_status <column>: sets that host_status column to now() for this host, as the owner role
# through STATUS_URL. Without STATUS_URL nothing is recorded (and the monitor will notice).
record_status() {
  local column=$1
  case "$column" in
    last_backup_ok_at | last_backup_failed_at | last_dump_ok_at | last_dump_failed_at) ;;
    *) log "record_status: unknown column $column"; return 1 ;;
  esac
  if [[ -z "${STATUS_URL:-}" ]]; then
    log "STATUS_URL is not set: $column not recorded in host_status"
    return 0
  fi
  "$PG_BIN/psql" "$STATUS_URL" -X -q -v ON_ERROR_STOP=1 -v host="$HOST_NAME" <<SQL
insert into host_status (host, reported_at, $column) values (:'host', now(), now())
on conflict (host) do update set $column = excluded.$column;
SQL
}
