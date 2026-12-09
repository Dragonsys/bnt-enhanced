<?php
// Router script for PHP's built-in server (php -S localhost:8000 -t public public/router.php).
// Routes every request to index.php, except real files and the installer.

// Under Apache or nginx this file is just another URL: do nothing there.
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    return;
}

$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

// The installer at /setup/ has its own index.php. Only this fixed list of folders is run, so the request path
// never decides which file is included.
const OWN_INDEX = ['/setup' => __DIR__ . '/setup/index.php'];
$folder = rtrim($requestPath, '/');
if (isset(OWN_INDEX[$folder]) && is_file(OWN_INDEX[$folder])) {
    require OWN_INDEX[$folder];
    return true;
}

// If it's a file that exists, serve it directly
if ($requestPath !== '/' && !str_contains($requestPath, '..') && file_exists(__DIR__ . $requestPath)) {
    return false;
}

// Otherwise, route to index.php
require __DIR__ . '/index.php';
