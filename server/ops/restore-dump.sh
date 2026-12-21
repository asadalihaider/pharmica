#!/usr/bin/env bash
# Restores a nightly encrypted dump (REC-2, Q-208) into an existing empty database:
#   restore-dump.sh <file.dump.gpg> <target database URL>
# Needs the Netrex backup private key in GNUPGHOME, which is kept offline and brought to the
# restore. The roles (pharmica_owner, pharmica_app) must exist first (database/bootstrap/roles.sql).
source "$(dirname "$0")/lib.sh"

file=${1:?usage: restore-dump.sh <file.dump.gpg> <target database URL>}
target=${2:?usage: restore-dump.sh <file.dump.gpg> <target database URL>}

gpg --batch --quiet --decrypt "$file" | "$PG_BIN/pg_restore" --exit-on-error --no-password --dbname="$target"
log "restored $file"
