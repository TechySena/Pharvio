<?php

declare(strict_types=1);

namespace Pharvio\Core;

/**
 * Central configuration access.
 *
 * Reads values from the environment snapshot created by Env::apply().
 */
final class Config
{
    /**
     * Retrieve a config value.
     *
     * Supports dot notation, e.g. config('database.host') reads
     * ENV_DB_HOST. Looks up known keys first, falls back to the raw
     * environment constant if it exists.
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        $map = [
            'app.name' => 'APP_NAME',
            'app.env' => 'APP_ENV',
            'app.debug' => 'APP_DEBUG',
            'app.url' => 'APP_URL',
            'app.timezone' => 'APP_TIMEZONE',
            'database.host' => 'DB_HOST',
            'database.port' => 'DB_PORT',
            'database.name' => 'DB_DATABASE',
            'database.username' => 'DB_USERNAME',
            'database.password' => 'DB_PASSWORD',
        ];

        if (isset($map[$key])) {
            $const = 'ENV_' . $map[$key];
            if (defined($const)) {
                return constant($const);
            }
            // APP_DEBUG is a boolean constant, not ENV_ prefixed.
            if ($map[$key] === 'APP_DEBUG' && defined('APP_DEBUG')) {
                return APP_DEBUG;
            }
            return $default;
        }

        $const = 'ENV_' . strtoupper(str_replace('.', '_', $key));
        return defined($const) ? constant($const) : $default;
    }
}