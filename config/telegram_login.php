<?php

return [
    'client_id' => env('TELEGRAM_LOGIN_CLIENT_ID'),
    'client_secret' => env('TELEGRAM_LOGIN_CLIENT_SECRET'),
    'origins' => array_filter(array_map('trim', explode(',', env('TELEGRAM_LOGIN_ORIGINS', '')))),
];
