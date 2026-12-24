<?php

return [
    'header' => 'Idempotency-Key',

    // How long a finished response can be replayed.
    'ttl_seconds' => 86400,

    // After this time an unfinished request is treated as crashed and may be retried.
    // Keep it longer than your slowest request.
    'lock_seconds' => 60,

    'max_key_length' => 255,

    // Response headers that are stored and replayed.
    'replay_headers' => ['Content-Type', 'Location'],
];
