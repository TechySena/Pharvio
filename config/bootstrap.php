<?php

declare(strict_types=1);

/**
 * Bootstraps the Pharvio application.
 *
 * Responsibilities:
 *  - Define path constants
 *  - Load the .env configuration
 *  - Register the custom autoloader
 *  - Set the application timezone
 *  - Register error handling
 *  - Start the session
 */

define('ROOT_PATH', dirname(__DIR__));
define('APP_PATH', ROOT_PATH . DIRECTORY_SEPARATOR . 'app');
define('CONFIG_PATH', ROOT_PATH . DIRECTORY_SEPARATOR . 'config');
define('RESOURCES_PATH', ROOT_PATH . DIRECTORY_SEPARATOR . 'resources');
define('VIEWS_PATH', RESOURCES_PATH . DIRECTORY_SEPARATOR . 'views');
define('STORAGE_PATH', ROOT_PATH . DIRECTORY_SEPARATOR . 'storage');
define('LOG_PATH', STORAGE_PATH . DIRECTORY_SEPARATOR . 'logs');
define('PUBLIC_PATH', ROOT_PATH . DIRECTORY_SEPARATOR . 'public');

require_once CONFIG_PATH . DIRECTORY_SEPARATOR . 'autoload.php';

// Load global helper functions (base_url, asset_url, route_url, view, e, ...)
require_once APP_PATH . DIRECTORY_SEPARATOR . 'Helpers' . DIRECTORY_SEPARATOR . 'helpers.php';

use Pharvio\Core\Env;
use Pharvio\Core\ErrorHandler;

// Provide a convenient response() helper used by routes and controllers.
function response(): \Pharvio\Core\Response
{
    return new \Pharvio\Core\Response();
}

// Load environment variables.
$env = new Env(ROOT_PATH . DIRECTORY_SEPARATOR . '.env');
if ($env->all() === []) {
    $env = new Env(ROOT_PATH . DIRECTORY_SEPARATOR . '.env.example');
}

// Timezone (default Africa/Accra).
$timezone = $env->get('APP_TIMEZONE', 'Africa/Accra');
date_default_timezone_set($timezone);
if (!defined('APP_TIMEZONE')) {
    define('APP_TIMEZONE', $timezone);
}

define('APP_ENV', $env->get('APP_ENV', 'local'));
define('APP_DEBUG', filter_var($env->get('APP_DEBUG', 'true'), FILTER_VALIDATE_BOOL));
define('APP_NAME', $env->get('APP_NAME', 'Pharvio'));
define('APP_URL', rtrim((string) $env->get('APP_URL', ''), '/'));

// Central error handling for the whole request lifecycle.
$errorHandler = new ErrorHandler(APP_DEBUG);
$errorHandler->register();

// Start a secure session.
if (session_status() === PHP_SESSION_NONE) {
    define('SESSION_TIMEOUT', max(60, (int) $env->get('SESSION_TIMEOUT', '1800')));

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_name('pharvio_session');
    session_start();
}

// CSRF token for the session (used across all forms/APIs later).
if (empty($_SESSION['_csrf'])) {
    $_SESSION['_csrf'] = bin2hex(random_bytes(32));
}