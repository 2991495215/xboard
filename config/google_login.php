<?php

return [
    'client_id' => env('GOOGLE_LOGIN_CLIENT_ID'),
    'client_secret' => env('GOOGLE_LOGIN_CLIENT_SECRET'),
    'origins' => env('GOOGLE_LOGIN_ORIGINS', env('GOOGLE_LOGIN_ORIGIN', '')),
];
