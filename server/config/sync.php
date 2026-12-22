<?php

return [

    // Changes after a server restore; carried on every sync response (SYN-5).
    // Q-039: revisit in the SYN-5 slice. A forgotten bump after a restore must not
    // silently skip re-sends; consider combining it with the PostgreSQL timeline ID.
    'server_epoch' => (int) env('SERVER_EPOCH', 1),

    // When that epoch started, RFC 3339 with its offset; null before any restore. Register entries
    // of what happened before it, numbered after it, are marked reissued (SAF-4, Q-247).
    'server_epoch_started_at' => env('SERVER_EPOCH_STARTED_AT') ?: null,

    // How long stage 2 waits for a missing device sequence before posting past it
    // with SEQUENCE_GAP, counted from the earliest document waiting behind the gap (TXN-1, Q-035).
    'sequence_gap_timeout_seconds' => (int) env('SEQUENCE_GAP_TIMEOUT_SECONDS', 600),

    // Server-side pepper mixed into each enrolment code before hashing, so stored hashes
    // cannot be matched against codes without it (SYN-7, Q-024). Required.
    'enrolment_code_pepper' => env('ENROLMENT_CODE_PEPPER'),

    // 32-byte libsodium secretbox key (base64, optionally prefixed "base64:") that seals each
    // tenant's recovery private key (SYN-2, Q-047). Never APP_KEY. Required.
    'recovery_kek' => env('RECOVERY_KEK'),

    // 32-byte Ed25519 seed (base64, optionally prefixed "base64:") that signs licence leases
    // (SYN-4, Q-078). Its public key goes to devices at registration. Required.
    'lease_signing_key' => env('LEASE_SIGNING_KEY'),

    // Days a lease runs past the end of the tenant's paid-through date (SYN-4, PRM-6, Q-078).
    'licence_grace_days' => (int) env('LICENCE_GRACE_DAYS', 7),

];
