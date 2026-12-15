<?php

declare(strict_types=1);

/**
 * PHARVIO — Front Controller.
 *
 * Every request that Apache routes here (through public/.htaccess) is handled
 * by this single entry point. It boots the application, registers all routes,
 * and dispatches the current request.
 */

// Full error reporting while the app boots so the ErrorHandler can take over.
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'bootstrap.php';

use Pharvio\Core\Router;

// Determine the base path so the app works from a subdirectory.
// APP_URL (e.g. http://localhost/pharvio) defines the browser-facing prefix.
$urlPath = parse_url(APP_URL, PHP_URL_PATH) ?: '';
$urlPath = $urlPath === '/' ? '' : rtrim($urlPath, '/');

// The request URI, made relative to the base path.
$requestUri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
$requestUri = '/' . ltrim($requestUri, '/');

if ($urlPath !== '') {
    if ($requestUri === $urlPath) {
        $requestUri = '/';
    } elseif (str_starts_with($requestUri, $urlPath . '/')) {
        $requestUri = substr($requestUri, strlen($urlPath));
    }
}
$requestUri = '/' . ltrim($requestUri, '/');

Router::setBasePath($urlPath);

require ROOT_PATH . DIRECTORY_SEPARATOR . 'routes' . DIRECTORY_SEPARATOR . 'web.php';
require ROOT_PATH . DIRECTORY_SEPARATOR . 'routes' . DIRECTORY_SEPARATOR . 'api.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// API requests are detected by prefix.
$isApi = str_starts_with($requestUri, '/api/');

Router::dispatch($method, $requestUri, $isApi);