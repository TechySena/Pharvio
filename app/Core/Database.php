<?php

declare(strict_types=1);

namespace Pharvio\Core;

use PDO;
use PDOException;

/**
 * Centralized PDO database connection (Singleton).
 *
 * Only one PDO instance is created per request. All models/repositories that
 * need a database connection call Database::connection().
 */
final class Database
{
    private static ?PDO $instance = null;

    public static function connection(): PDO
    {
        if (self::$instance === null) {
            self::$instance = self::connect();
        }

        return self::$instance;
    }

    private static function connect(): PDO
    {
        $host = defined('ENV_DB_HOST') ? ENV_DB_HOST : '127.0.0.1';
        $port = defined('ENV_DB_PORT') ? ENV_DB_PORT : '3306';
        $name = defined('ENV_DB_DATABASE') ? ENV_DB_DATABASE : 'pharvio';
        $user = defined('ENV_DB_USERNAME') ? ENV_DB_USERNAME : 'root';
        $pass = defined('ENV_DB_PASSWORD') ? ENV_DB_PASSWORD : '';

        $dsn = "mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4";

        try {
            $pdo = new PDO($dsn, $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci",
            ]);
        } catch (PDOException $e) {
            // Do not leak credentials; rethrow a clean, safe error.
            throw new PDOException(
                'Database connection failed. Check your .env configuration and ensure MySQL is running.',
                (int) $e->getCode()
            );
        }

        return $pdo;
    }
}