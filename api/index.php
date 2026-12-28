<?php

// Ensure writable /tmp directories exist on Vercel's read-only serverless filesystem
foreach (['/tmp/views', '/tmp/mpdf_tmp', '/tmp/storage/framework/views', '/tmp/storage/framework/cache', '/tmp/storage/logs'] as $dir) {
    if (! is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
}

// Normalize non-base64 APP_KEY if provided as a plain passphrase
$key = getenv('APP_KEY');
if (is_string($key) && $key !== '' && ! str_starts_with($key, 'base64:')) {
    $norm = 'base64:' . base64_encode(hash('sha256', $key, true));
    putenv("APP_KEY={$norm}");
    $_ENV['APP_KEY'] = $norm;
    $_SERVER['APP_KEY'] = $norm;
}

// Forward Vercel requests to Laravel's standard front controller
require __DIR__ . '/../public/index.php';
