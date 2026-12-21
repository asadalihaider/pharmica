#!/usr/bin/env bash
# Restores the pgBackRest backup into an empty or stopped data directory (REC-2, REC-3):
#   restore-pitr.sh <data directory> [--time '2026-12-21 10:15:00+05']
# Without --time it replays all archived WAL (the latest point). With --time it stops there and
# promotes. PostgreSQL is not started: check postgresql.auto.conf, then start it yourself.
source "$(dirname "$0")/lib.sh"

target_dir=${1:?usage: restore-pitr.sh <data directory> [--time TIMESTAMP]}
shift
# Named on the command line, not left in the environment: pgBackRest copies them into the
# restore_command it writes, which the restored server runs without this script's environment.
args=(--stanza="$PGBACKREST_STANZA" --pg1-path="$target_dir" --delta)
[[ -n "${PGBACKREST_CONFIG:-}" ]] && args=(--config="$PGBACKREST_CONFIG" "${args[@]}")
if [[ "${1:-}" == "--time" ]]; then
  args+=(--type=time "--target=${2:?--time needs a timestamp}" --target-action=promote)
fi

mkdir -p "$target_dir"
chmod 700 "$target_dir"
pgbackrest "${args[@]}" restore
log "restored into $target_dir; start PostgreSQL there to replay WAL"
