<?php

return [
    'app_id' => env('META_APP_ID'),
    'config_id' => env('META_CONFIG_ID'),
    'secret' => env('META_APP_SECRET'),
    'verify' => env('META_WEBHOOK_VERIFY_TOKEN'),
    'version' => env('META_GRAPH_VERSION', 'v27.0'),
];
