<?php
// Copy this file to config.php and fill it in. config.php must never be committed:
// it holds the database password, and the repository is public.
return [
    // Full address of the site, no slash at the end. Used in emails and for secure cookies.
    'base_url' => 'https://www.example.co.uk',

    'db' => [
        'host' => 'localhost',
        'port' => 3306,
        'name' => '',
        'user' => '',
        'password' => '',
    ],

    'mail' => [
        // 'mail' sends real email. 'log' writes it to app/storage/mail.log, for testing.
        'transport' => 'mail',
        'from' => 'noreply@example.co.uk',
    ],

    // Where postcodes are looked up. Leave as null to use https://api.postcodes.io.
    'postcode_api' => null,

    // Leave as null unless the admin dashboard shows the wrong IP address for you.
    // If a proxy or CDN hides visitors' addresses, name the $_SERVER key it sets,
    // e.g. 'HTTP_CF_CONNECTING_IP'. Only do so if ALL traffic passes through that proxy,
    // otherwise visitors can fake their address and dodge bans.
    'client_ip_key' => null,
];
