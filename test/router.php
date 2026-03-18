<?php
/**
 * Built-in server router.
 * Usage: php -S localhost:8899 -t test/ test/router.php
 */
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

// API routes → api.php
if (str_starts_with($uri, '/api/')) {
    require __DIR__ . '/api.php';
    return true;
}

// Static files
$file = __DIR__ . $uri;
if ($uri !== '/' && is_file($file)) {
    return false; // let built-in server handle it
}

// Default → index.html
$file = __DIR__ . '/index.html';
if (is_file($file)) {
    header('Content-Type: text/html');
    readfile($file);
    return true;
}

http_response_code(404);
echo '404';
