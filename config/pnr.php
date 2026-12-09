<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Backup alert check
    |--------------------------------------------------------------------------
    |
    | When the server cron has not run the PNR alert check for a few minutes, the app runs it itself right after
    | serving a page to a signed-in user (App\Http\Middleware\RunPnrAlertsWhenDue).
    | Empty = automatic: on for the real web server, off in tests and on the local `php -S` dev server.
    | PNR_ALERTS_BACKUP_CHECK=false switches it off, =true forces it on.
    |
    */

    'backup_check' => env('PNR_ALERTS_BACKUP_CHECK'),

];
