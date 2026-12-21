#!/usr/bin/env bash
# Run from cron every 5 minutes on each server (REC-5, Q-210): records in host_status this host's
# disk use (the fullest of DISK_PATHS) and, where PGBACKREST_CONFIG is set, the stop time of the
# latest pgBackRest backup. monitor:check alerts when a host stops reporting for 15 minutes.
source "$(dirname "$0")/lib.sh"

: "${STATUS_URL:?STATUS_URL is required}"
read -r -a paths <<<"${DISK_PATHS:-/}"

disk=0
for path in "${paths[@]}"; do
  used=$(df -P "$path" | awk 'NR == 2 { sub("%", "", $5); print $5 }')
  (( used > disk )) && disk=$used
done

info='[]'
if [[ -n "${PGBACKREST_CONFIG:-}" ]]; then
  info=$(pgbackrest --output=json info) || { log "pgbackrest info failed"; info='[]'; }
fi

"$PG_BIN/psql" "$STATUS_URL" -X -q -v ON_ERROR_STOP=1 -v host="$HOST_NAME" -v disk="$disk" -v info="$info" <<'SQL'
with latest as (
  select to_timestamp(max((b -> 'timestamp' ->> 'stop')::bigint)) as stop
    from json_array_elements(:'info'::json) s, json_array_elements(coalesce(s -> 'backup', '[]'::json)) b
)
insert into host_status (host, reported_at, disk_used_percent, last_backup_ok_at)
select :'host', now(), :'disk'::smallint, latest.stop from latest
on conflict (host) do update set
  reported_at = excluded.reported_at,
  disk_used_percent = excluded.disk_used_percent,
  last_backup_ok_at = greatest(host_status.last_backup_ok_at, excluded.last_backup_ok_at);
SQL
log "reported $HOST_NAME: disk ${disk}%"
