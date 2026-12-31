<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Phase 2 late/missed-order settlement writes
    |--------------------------------------------------------------------------
    |
    | Coverage inspection stays read-only and always available. Creating cases,
    | approving them, posting to a later bill and reversing posted amounts are
    | money-changing operations and stay disabled until business rules are
    | confirmed and UAT enables this flag explicitly.
    |
    */
    'late_write_enabled' => (bool) env('SETTLEMENT_LATE_WRITE_ENABLED', false),

    // Preview credentials are short-lived and must be re-issued after expiry.
    'preview_ttl_minutes' => (int) env('SETTLEMENT_PREVIEW_TTL_MINUTES', 30),

    // A processing item older than this may be considered abandoned by the
    // scheduled reconciliation command.
    'operation_item_timeout_minutes' => (int) env('SETTLEMENT_OPERATION_ITEM_TIMEOUT_MINUTES', 15),
];
