<?php

/*
| Nightly database backup (php artisan backup:database). Read through config()
| so the values still work after `php artisan optimize` caches the config —
| env() returns null at runtime once the config is cached.
*/

return [
    // Full path to pg_dump when it is not on the server's PATH.
    'pg_dump_path' => env('PG_DUMP_PATH', 'pg_dump'),

    // Dumps older than this many days are deleted after each good backup
    // (the newest few are always kept). 0 = keep everything.
    'keep_days' => (int) env('BACKUP_KEEP_DAYS', 30),

    // Never delete below this many dumps, however old they are.
    'keep_min' => (int) env('BACKUP_KEEP_MIN', 7),
];
