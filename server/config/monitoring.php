<?php

/*
 * Monitoring (REC-5; Q-191, Q-206, Q-207, Q-210). `monitor:check` runs every 5 minutes and emails
 * alert_email when a check starts failing, every repeat_hours while it fails, and once when it
 * clears. The limits are the owner's defaults (Q-207).
 */
return [
    'alert_email' => env('MONITOR_ALERT_EMAIL'),

    // Where the monitor keeps what it has sent. Not the app's cache: that is Redis, and the monitor
    // must still alert when Redis is down.
    'cache_store' => env('MONITOR_CACHE_STORE', 'file'),

    'repeat_hours' => (int) env('MONITOR_REPEAT_HOURS', 6),

    // WAL archiving and backups exist only where pgBackRest is set up (the VPS, slice 16b); on the
    // Mac these checks stay off unless switched on.
    'wal_required' => (bool) env('MONITOR_WAL_REQUIRED', false),
    'backups_required' => (bool) env('MONITOR_BACKUPS_REQUIRED', false),

    'wal_archive_max_minutes' => (int) env('MONITOR_WAL_ARCHIVE_MAX_MINUTES', 5),
    'backup_max_hours' => (int) env('MONITOR_BACKUP_MAX_HOURS', 26),
    'host_report_max_minutes' => (int) env('MONITOR_HOST_REPORT_MAX_MINUTES', 15),
    'disk_max_percent' => (int) env('MONITOR_DISK_MAX_PERCENT', 80),
    'queue' => env('MONITOR_QUEUE', 'default'),
    'queue_max_jobs' => (int) env('MONITOR_QUEUE_MAX_JOBS', 500),
    'inbox_pending_max_minutes' => (int) env('MONITOR_INBOX_PENDING_MAX_MINUTES', 10),
    // Alert when this many of a store's documents went to review in the last 24 hours.
    'review_alert_count' => (int) env('MONITOR_REVIEW_ALERT_COUNT', 10),
    'unsynced_max_hours' => (int) env('MONITOR_UNSYNCED_MAX_HOURS', 24),
    'lease_warning_days' => (int) env('MONITOR_LEASE_WARNING_DAYS', 3),
];
