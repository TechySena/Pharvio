<?php

declare(strict_types=1);

/**
 * Custom PSR-0 style autoloader for the Pharvio application.
 *
 * Namespaces map onto folders as follows:
 *   Pharvio\Controllers -> app/Controllers/
 *   Pharvio\Models      -> app/Models/
 *   Pharvio\Core        -> app/Core/
 *   ... and so on.
 *
 * This removes the need for Composer entirely.
 */

spl_autoload_register(static function (string $class): void {
    // Only handle classes in the Pharvio namespace.
    if (!str_starts_with($class, 'Pharvio\\')) {
        return;
    }

    $relative = substr($class, strlen('Pharvio\\'));
    $path = ROOT_PATH . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR
        . str_replace('\\', DIRECTORY_SEPARATOR, $relative) . '.php';

    if (is_file($path)) {
        require_once $path;
    }
});