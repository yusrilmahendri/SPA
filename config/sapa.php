<?php

return [
    'contact' => env('SAPA_CONTACT_EMAIL', env('MAIL_FROM_ADDRESS')),
    'adsense' => ['publisher' => env('ADSENSE_PUBLISHER_ID'), 'enabled' => false],
    'provider' => 'meta',
    'gateway_url' => env('WHATSAPP_GATEWAY_URL', 'http://127.0.0.1:3001'),
    'gateway_token' => env('WHATSAPP_GATEWAY_TOKEN'),
    'tests' => array_filter(explode(',', env('WA_TEST_NUMBERS', ''))),
    'local_admin' => [
        'name' => env('ADMIN_NAME', 'Administrator'),
        'email' => env('ADMIN_EMAIL'),
        'password' => env('ADMIN_PASSWORD'),
    ],
    'admin' => env('BOOTSTRAP_ADMIN_EMAIL', 'admin@example.test'),
    'password' => env('BOOTSTRAP_ADMIN_PASSWORD'),
];
