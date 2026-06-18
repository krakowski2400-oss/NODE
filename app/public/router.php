<?php
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
$routes = [
    '/api/xml/preview' => __DIR__ . '/api/xml/preview.php',
    '/api/jobs/start' => __DIR__ . '/api/jobs/start.php',
    '/api/jobs/status' => __DIR__ . '/api/jobs/status.php',
    '/api/jobs/download' => __DIR__ . '/api/jobs/download.php',
    '/api/jobs/cancel' => __DIR__ . '/api/jobs/cancel.php',
    '/api/jobs/list' => __DIR__ . '/api/jobs/list.php',
    '/api/jobs/file' => __DIR__ . '/api/jobs/file.php',
    '/api/dev/process' => __DIR__ . '/api/dev/process.php',
];

if (isset($routes[$path])) {
    require $routes[$path];
    return true;
}

$file = __DIR__ . $path;
if ($path !== '/' && is_file($file)) {
    return false;
}

require __DIR__ . '/index.html';
return true;
