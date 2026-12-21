#!/usr/bin/env bash
# The nightly encrypted dump (REC-2, Q-208): pg_dump in custom format, encrypted with GnuPG to the
# Netrex backup public key (DUMP_RECIPIENT), so this server cannot read its own dumps. Writes
# DUMP_DIR/pharmica-<UTC time>.dump.gpg, removes dumps older than DUMP_KEEP_DAYS, and records the
# result in host_status (REC-5, Q-210). Copying it to the second provider is slice 16b.
source "$(dirname "$0")/lib.sh"

: "${DUMP_URL:?DUMP_URL is required}"
: "${DUMP_DIR:?DUMP_DIR is required}"
: "${DUMP_RECIPIENT:?DUMP_RECIPIENT is required}"
keep_days=${DUMP_KEEP_DAYS:-14}

fail() {
  log "nightly dump FAILED: $*"
  rm -f "${partial:-}"
  record_status last_dump_failed_at || true
  exit 1
}

mkdir -p "$DUMP_DIR"
final="$DUMP_DIR/pharmica-$(date -u +%Y%m%dT%H%M%SZ).dump.gpg"
partial="$final.partial"

if ! "$PG_BIN/pg_dump" --format=custom --no-password "$DUMP_URL" \
  | gpg --batch --yes --trust-model always --encrypt --recipient "$DUMP_RECIPIENT" --output "$partial"; then
  fail "pg_dump or gpg exited with an error"
fi
[[ -s "$partial" ]] || fail "the encrypted dump is empty"
mv "$partial" "$final"

find "$DUMP_DIR" -maxdepth 1 -name 'pharmica-*.dump.gpg' -mtime +"$keep_days" -delete
log "nightly dump written: $final"
record_status last_dump_ok_at
echo "$final"
