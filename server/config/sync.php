<?php

return [

    // Changes after a server restore; carried on every sync response (SYN-5).
    // Q-039: revisit in the SYN-5 slice. A forgotten bump after a restore must not
    // silently skip re-sends; consider combining it with the PostgreSQL timeline ID.
    'server_epoch' => (int) env('SERVER_EPOCH', 1),

    // How long stage 2 waits for a missing device sequence before posting past it
    // with SEQUENCE_GAP, counted from the earliest document waiting behind the gap (TXN-1, Q-035).
    'sequence_gap_timeout_seconds' => (int) env('SEQUENCE_GAP_TIMEOUT_SECONDS', 600),

    // Server-side pepper mixed into each enrolment code before hashing, so stored hashes
    // cannot be matched against codes without it (SYN-7, Q-024). Required.
    'enrolment_code_pepper' => env('ENROLMENT_CODE_PEPPER'),

];
