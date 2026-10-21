<?php
// Copy OUTSIDE the public document root; never put a real password in Git.
return [
    'database' => [
        'host' => 'sql104.byethost7.com',
        'name' => 'b7_40488591_goldbedrock',
        'user' => 'b7_40488591',
        'password' => '', // Enter privately on your hosting account.
    ],
    'panel' => [
        'url' => '', // HTTPS Pterodactyl panel URL, without a trailing slash.
        'server' => '', // Short server identifier from its panel URL.
        'key' => '', // Client API key, stored ONLY in this private file.
    ],
];
