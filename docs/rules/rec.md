# Hosting and recovery (REC)

- **REC-1 Servers:** one app server (Laravel, Redis, Horizon) and one database server, in the region with the best measured latency from Gujranwala.
- **REC-2 Backups:** pgBackRest pushes WAL asynchronously to object storage in a second location, with `archive_timeout = 60` seconds so a quiet database still ships a segment every minute; plus a nightly encrypted dump to a second provider; prescription files are copied off-site. No synchronous replication.
- **REC-3 What a server loss costs:** up to about two minutes of server-only data. Counters keep selling, keep every bill until it is acknowledged and re-send after the restore, so sales are not lost; the loss can only affect back-office entries. The restore report states the lost time window so the owner can re-enter back-office work from that window.
- **REC-4 Restore drill and targets:** a full timed restore passes before any pharmacy depends on the product, then monthly. Target, signed by the business owner: restore within 4 hours; counters keep selling throughout.
- **REC-5 Monitoring:** alerts for database health, WAL archive age, backup failures, queue and inbox backlog, review-queue growth, disk, failed jobs and counters unsynced for more than 24 hours.
- **REC-6 Later:** a warm standby with scripted, fenced failover is added after ten paying stores.
