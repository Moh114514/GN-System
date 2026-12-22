<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Order lifecycle recovery and combined actions
    |--------------------------------------------------------------------------
    |
    | Snapshot-backed completion restore, edited-order reconfirmation, rollback
    | and the one-submit void/delete actions are released in stages. Both flags
    | default to false so an upgraded instance keeps the pre-release write
    | surface until UAT explicitly enables the corresponding capability.
    |
    | - recovery_enabled: snapshot rollback, complete-existing, restore-completion
    | - combined_actions_enabled: void-completed and delete-with-effects
    |
    */
    'recovery_enabled' => (bool) env('ORDER_LIFECYCLE_RECOVERY_ENABLED', false),
    'combined_actions_enabled' => (bool) env('ORDER_LIFECYCLE_COMBINED_ACTIONS_ENABLED', false),
];
