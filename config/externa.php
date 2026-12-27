<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Standalone direct and group chats (deprecated in 1.6, removed in 2.0)
    |--------------------------------------------------------------------------
    |
    | Controls the /chat hub in the navigation and starting or growing direct and
    | group chats. Existing chats stay readable and exportable either way
    | (`php artisan externa:export-direct-chats`). Item comment threads and the AI
    | assistant do not depend on this flag.
    |
    | Unset (null): the install decides. New installs start with it off; installs
    | that already had users when they upgraded to 1.6 keep it on (the
    | `chat.standalone` project setting written by the 1.6 migration).
    | true / false: this value wins over the stored one.
    |
    */

    'chat' => [
        'standalone' => env('EXTERNA_CHAT_STANDALONE'),
    ],

];
