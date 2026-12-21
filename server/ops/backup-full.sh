#!/usr/bin/env bash
# A pgBackRest backup (REC-2): `backup-full.sh [full|diff|incr]`, default full. Records the result
# in host_status (last_backup_ok_at or last_backup_failed_at) for monitor:check (REC-5, Q-210).
source "$(dirname "$0")/lib.sh"

type=${1:-full}
case "$type" in full | diff | incr) ;; *) log "usage: backup-full.sh [full|diff|incr]"; exit 2 ;; esac

if pgbackrest --type="$type" backup; then
  log "pgBackRest $type backup succeeded"
  record_status last_backup_ok_at
else
  status=$?
  log "pgBackRest $type backup FAILED (exit $status)"
  record_status last_backup_failed_at || true
  exit "$status"
fi
