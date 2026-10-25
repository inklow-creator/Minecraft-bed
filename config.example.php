<?php
// Copy to config.php beside login.php. Keep .htaccess protection; never put real credentials in Git.
if (!defined('GOLDCRAFT_INTERNAL')) { http_response_code(404); exit; }
return [
    'database' => [
        'host' => 'sql104.byethost7.com',
        'name' => 'b7_40488591_goldbedrock',
        'user' => 'b7_40488591',
        'password' => '', // Enter privately on your hosting account.
    ],
    'panel' => [
        'url' => '', // HTTPS by default; HTTP requires explicit allow_http below.
        'server' => '', // Short server identifier from its panel URL.
        'key' => '', // Client API key, stored ONLY in this private file.
        'servers' => [], // Optional identifier => display name map for multiple servers.
        'allow_http' => false, // Enable only when HTTP transport has been explicitly chosen.
    ],
];
