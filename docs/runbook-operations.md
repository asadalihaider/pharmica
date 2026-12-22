# Runbook: deploy, backups, restores and alerts

For Netrex operators. It covers the production layout (REC-1), the backups (REC-2), monitoring (REC-5) and the two restore paths. Slice 16a wrote it and tested every script on a Mac (Q-205, Q-209); slice 16b follows it end to end on the VPS and fills in the provider details marked **16b**. The restore drill (REC-4) is slice 17 and has its own runbook.

The Mac set-up for the online MVP is in `runbook-mac-herd.md`; this runbook does not repeat it.

## 1. Layout

| Server | Runs | Holds |
|---|---|---|
| App server (`app1`) | Laravel (PHP 8.5) behind the web server, Redis, the queue worker, the scheduler | The app code, `.env`, Redis data |
| Database server (`db1`) | PostgreSQL 18, pgBackRest, the nightly dump | The database, the WAL archive spool, the dumps until copied off |

Off the servers (**16b**): pgBackRest's repository in object storage in a second location; the nightly dumps at a second provider; the uptime check at a third party outside the hosting provider, alerting by email that does not pass through the app server (REC-5, Q-191).

There is no standby (D3, REC-6). A lost database server is restored from the backups (section 6).

## 2. Deploy

### First install

1. Database server: install PostgreSQL 18 and pgBackRest from the PostgreSQL apt repository, and GnuPG (ships with Ubuntu).
2. Create the roles and database: `PHARMICA_OWNER_PASSWORD=… PHARMICA_APP_PASSWORD=… bash server/database/bootstrap/setup.sh pharmica` as the PostgreSQL superuser.
3. App server: PHP 8.5 with `pdo_pgsql`, `redis` and `sodium`; Composer; Redis.
4. Copy the code, run `composer install --no-dev --optimize-autoloader`, write `.env` from `.env.example` (section 2.1), then `php artisan migrate --database=pgsql_owner --force`.
5. Start the queue worker and the scheduler under the process supervisor (section 2.2).
6. Set up backups (section 4) and the host reports (section 5.3), then check that `php artisan monitor:check` reports `0 failing`.

### 2.1 Settings in `.env` for monitoring

| Setting | Value |
|---|---|
| `MONITOR_ALERT_EMAIL` | The Netrex operations mailbox. Without it alerts are only logged (and logged as critical). |
| `MAIL_MAILER` and the `MAIL_*` settings | A working mailer. Send a test alert after setting it (section 5.4). |
| `MONITOR_WAL_REQUIRED` | `true` in production; `false` on the Mac. |
| `MONITOR_BACKUPS_REQUIRED` | `true` in production; `false` on the Mac. |
| `MONITOR_CACHE_STORE` | `file` (the default). The monitor keeps what it has sent there, not in Redis, so it still alerts when Redis is down. |
| Other `MONITOR_*` | Leave at their defaults (Q-207); see `server/config/monitoring.php`. |

### 2.2 Background processes

- Queue worker: `php artisan queue:work redis` (Horizon is in the fixed stack but not installed yet; when it is, it replaces this line).
- Scheduler: cron, every minute, as the app's user: `* * * * * cd /srv/pharmica/server && php artisan schedule:run >> /dev/null 2>&1`. It runs `inbox:sweep` every minute, `monitor:check` every 5 minutes, `stock:flag-unmatched-quick-receives` hourly, and nightly (Asia/Karachi) `audit:chain` at 02:15 and `reconcile:nightly` at 02:30.

### Each release

1. `git pull` the merged `main`, then `composer install --no-dev --optimize-autoloader`.
2. `php artisan migrate --database=pgsql_owner --force`. Migrations are append-only and checksummed (`migrations:checksums --check`).
3. `php artisan config:cache && php artisan route:cache && php artisan view:cache`.
4. `php artisan queue:restart`.
5. Watch the next `monitor:check` run (`storage/logs`) for new failures.

## 3. Keys

Keep each key in the Netrex password manager, and the backup private key also offline (printed or on a USB stick in a safe). A key that exists only on a server is lost with it.

| Key | Where it lives | Without it |
|---|---|---|
| pgBackRest `repo1-cipher-pass` | `pgbackrest.conf` on the database server; a copy in the password manager | The repository cannot be read: no point-in-time restore |
| Netrex backup GnuPG key pair | Public key on the database server; private key offline only | Dumps cannot be read |
| `LEASE_SIGNING_KEY`, `APP_KEY`, the recovery and other keys in `.env` | `.env` on the app server; a copy in the password manager | Counters cannot verify leases; sessions and encrypted values break |

Create the backup key pair once, on an operator's own computer, not on a server:

```bash
gpg --quick-generate-key 'Netrex backups <backups@netrex.example>' default default never
gpg --armor --export backups@netrex.example > netrex-backups.pub.asc
gpg --armor --export-secret-keys backups@netrex.example > netrex-backups.secret.asc
```

Import only `netrex-backups.pub.asc` on the database server (`gpg --import` as the user that runs the dump) and set `DUMP_RECIPIENT` to its fingerprint. Store `netrex-backups.secret.asc` offline.

## 4. Backups (REC-2)

The scripts are in `server/ops`. Their settings come from `/etc/pharmica/ops.env` (copy `ops.env.example`; readable only by the `postgres` user). They write their results to `host_status` as the owner role (Q-210), which `monitor:check` reads.

### 4.1 pgBackRest and WAL archiving

1. Render `ops/pgbackrest.conf.template` to `/etc/pgbackrest/pgbackrest.conf`: the repository path (**16b**: `repo1-type=s3` and the bucket in the second location), a long random `repo1-cipher-pass`, the spool, lock and log paths, and `pg1-path`, `pg1-port`, `pg1-socket-path`. `pg1-user=postgres` stays.
2. Render `ops/postgresql.backup.conf.template` next to `postgresql.conf` and `include` it. It sets `wal_level = replica`, `archive_mode = on`, `archive_timeout = 60` and the `archive-push` command. Restart PostgreSQL (archive_mode needs a restart).
3. `sudo -u postgres pgbackrest --stanza=pharmica stanza-create`, then `sudo -u postgres pgbackrest --stanza=pharmica check`.
4. Take the first full backup: `sudo -u postgres server/ops/backup-full.sh full`.

`archive_timeout = 60` makes PostgreSQL ship a segment every minute while anything is written, so a server loss costs about two minutes of server-only data (REC-3). Right after PostgreSQL starts, the first forced switch can wait up to `checkpoint_timeout` (5 minutes): the checkpointer starts during startup recovery and sleeps a full checkpoint interval before it honours `archive_timeout`. A WAL archive alert in the first few minutes after a restart is expected and clears on its own; a later one is not.

### 4.2 Nightly encrypted dump

`ops/backup-dump.sh` runs `pg_dump --format=custom` as the `postgres` superuser over the local socket (the owner role cannot dump: `FORCE ROW LEVEL SECURITY` hides rows from it), encrypts the stream with GnuPG to `DUMP_RECIPIENT`, writes `DUMP_DIR/pharmica-<UTC time>.dump.gpg`, and removes dumps older than `DUMP_KEEP_DAYS` (default 14). **16b** adds the copy to the second provider.

### 4.3 Cron on the database server (user `postgres`)

```
# Full backup on Sunday, differential on other days, both at 01:30 Asia/Karachi (20:30 UTC).
30 20 * * 0   /srv/pharmica/server/ops/backup-full.sh full
30 20 * * 1-6 /srv/pharmica/server/ops/backup-full.sh diff
# Nightly encrypted dump at 03:00 Asia/Karachi (22:00 UTC), after reconcile:nightly.
0 22 * * *    /srv/pharmica/server/ops/backup-dump.sh
# Host report every 5 minutes.
*/5 * * * *   /srv/pharmica/server/ops/report-host.sh
```

On the app server, only the host report runs (with `PGBACKREST_CONFIG` empty and `HOST_NAME=app1`).

## 5. Monitoring (REC-5)

### 5.1 How alerts work

`monitor:check` runs every 5 minutes on the app server. Each failing check has a key, for example `disk:db1` or `unsynced:4:12` (store 4, counter 12). One email per run goes to `MONITOR_ALERT_EMAIL` when there is news: a failure that started, a failure still going 6 hours after it was last sent, or a failure that cleared (Q-206). Every failure is also logged at error level in `storage/logs`.

The store sees one alert itself: owners and managers get a banner on every back-office page, and the counter shows "Sync soon", when a counter's lease ends within 3 days (Q-191, Q-206).

### 5.2 Alerts and first response

| Key | Means | First response |
|---|---|---|
| `database:pgsql`, `database:pgsql_owner` | The app or owner role cannot connect | Is PostgreSQL up on `db1` (`systemctl status postgresql`)? Network between the servers? Passwords in `.env`? Counters keep selling meanwhile. |
| `wal_archive` | No WAL segment archived for 5 minutes, or archive attempts failed | `sudo -u postgres pgbackrest --stanza=pharmica check`; the pgBackRest log; object storage credentials and reachability. Expected for a few minutes after a restart (section 4.1). |
| `backup` | No successful pgBackRest backup in 26 hours, or the last one failed | Read the pgBackRest log, fix, run `backup-full.sh diff` by hand. |
| `dump` | No successful nightly dump in 26 hours, or the last one failed | Run `backup-dump.sh` by hand and read its output; disk space in `DUMP_DIR`; the public key in the `postgres` user's keyring. |
| `host:<host>` | The host has not reported for 15 minutes | Is the server up? Is its cron running `report-host.sh`? Is `STATUS_URL` right? |
| `disk:<host>` | A watched volume is over 80 % full | Find what grew (`du`); old dumps, WAL spool, logs. Do not delete WAL from `pg_wal` by hand. |
| `queue_backlog` | More than 500 jobs waiting, or the queue cannot be read | Is the queue worker running? `php artisan queue:work` logs; Redis memory. "Cannot read the queue" means Redis is down: `systemctl status redis-server`. Sessions and the back office need it too. |
| `failed_jobs` | A job failed since the last check | `php artisan queue:failed`; read the exception; retry with `queue:retry <id>` once fixed. |
| `inbox_backlog:<store>` | A document has been pending for over 10 minutes | Queue worker and scheduler (`inbox:sweep`) running? The `failed_jobs` alert usually comes with it. |
| `review_growth:<store>` | 10 or more of the store's documents went to review in 24 hours | Look at the review reasons (`document_postings.review_reason`); often one counter or one catalog gap. Tell the store. |
| `unsynced:<store>:<counter>` | A counter has not synced for over 24 hours | Call the store: is the counter on, and online? A phone hotspot syncs it. |
| `lease:<store>:<counter>` | A counter's lease ends within 3 days | The store sees it too. Call if it is not synced within a day; check the paid-through date if the lease is short because of billing. |
| `reconciliation:<store>` | Last night's reconciliation found a product-quantity or khata difference | Open the store's Reconciliation page; nothing is corrected automatically (ACC-2). Investigate before the store's next count. |
| `link_queue` | A catalog linking queue row is past its due time (23:59 Karachi the same day if requested before 18:00, else 12:00 the next day) | `php artisan catalog:queue --staff=<email>`; link the oldest rows (runbook-mac-herd section 9). |
| `check:<name>` | A check itself could not run | Read the logged exception; the check's subject is unwatched until it is fixed. |

### 5.3 Host reports

`ops/report-host.sh` runs from cron every 5 minutes on each server (section 4.3). It writes the fullest of `DISK_PATHS` as `disk_used_percent`, and on the database server the stop time of the latest pgBackRest backup.

### 5.4 Checking the alert path

After any change to mail settings: stop the queue worker for 11 minutes on a test store with a pending document, or set `MONITOR_QUEUE_MAX_JOBS=0` briefly, and confirm the email arrives and then a "Cleared" one. The outside uptime check (**16b**) covers the case where the app server itself is down and cannot send.

## 6. Restores

Write down when each step starts and ends: REC-3's restore report states the lost window, and the drill (slice 17) times it.

### 6.1 From pgBackRest (preferred: loses at most about two minutes)

1. On a database server with PostgreSQL 18 and pgBackRest installed and `/etc/pgbackrest/pgbackrest.conf` restored (with the cipher pass from the password manager), and PostgreSQL stopped:
2. `sudo -u postgres server/ops/restore-pitr.sh /var/lib/postgresql/18/main` replays every archived segment. To stop at a moment instead, add `--time '2026-12-21 10:15:00+05'`.
3. Check `postgresql.auto.conf` (pgBackRest wrote the `restore_command`), start PostgreSQL, and wait until `select pg_is_in_recovery()` returns `f`.
4. The steps after the database is back (advancing identity sequences, the `server_epoch` change with `SERVER_EPOCH_STARTED_AT` set to that moment (register entries of earlier sales are then marked reissued, Q-247), unknown devices, the restore report) are slice 17's runbook. Do not reopen the app before them.

### 6.2 From the nightly dump (when the pgBackRest repository is lost)

1. Bring the backup private key to the restore machine and import it into a dedicated `GNUPGHOME`.
2. Create the roles and an empty database: `bash server/database/bootstrap/setup.sh pharmica`.
3. `GNUPGHOME=… server/ops/restore-dump.sh pharmica-<time>.dump.gpg postgresql:///pharmica` as the superuser.
4. Remove the private key from the machine when done. Everything after the dump's time is lost from the server; counters re-send their bills (SYN-5).

## 7. Testing the scripts on the Mac

`cd server && composer test:ops` starts a throwaway PostgreSQL 18 cluster on port 54329 with archiving to a local encrypted repository, then tests a quiet database shipping WAL, a full backup and point-in-time restore, the encrypted dump round trip, that the dump cannot be read without the private key, and the host reports (Q-209). It needs `brew install pgbackrest gnupg` and takes about 2 minutes. `OPS_KEEP=1` keeps the cluster's directory for debugging.

## 8. Billing and unpaid stores (PRM-6)

- Record a payment: `php artisan tenants:paid-through <slug> <YYYY-MM-DD> --staff=<email>`. Leases and the web follow it at once.
- From the day after the paid-through date, the store's owners and managers see "Payment due" with the day the store becomes read-only: the paid-through date plus `LICENCE_GRACE_DAYS` (7) plus one, Asia/Karachi.
- From then the store is unpaid: back-office entries (invoices, quick-receive, counts, opening stock, distributor returns and payments, quarantine) are refused; users, products, customers and settings stay editable; counters refuse new sales at their next sync, but every pending bill still syncs and posts. The owner can always download their data from Setup > Export data.
- To lift it, record the payment with a later date; counters sell again at their next sync.
- To make a store unpaid at once, set a paid-through date more than the grace days in the past.
