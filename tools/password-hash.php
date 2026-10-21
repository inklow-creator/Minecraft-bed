<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$password = rtrim(stream_get_contents(STDIN), "\r\n");
if (strlen($password) < 12 || strlen($password) > 72) { fwrite(STDERR, "Use a password between 12 and 72 bytes.\n"); exit(1); }
echo password_hash($password, PASSWORD_DEFAULT), PHP_EOL;
