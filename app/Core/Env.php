<?php

declare(strict_types=1);

namespace Pharvio\Core;

/**
 * Loads environment variables from a .env file into PHP constants.
 *
 * Values are intentionally stored as a snapshot of the real environment at
 * boot time (see env() and config() helpers). Sensitive values are never
 * exposed to the browser; they live only on the server.
 */
final class Env
{
    private array $values = [];

    public function __construct(string $path)
    {
        $this->load($path);
        $this->apply();
    }

    /**
     * Parse a standard KEY=VALUE .env file.
     */
    public function load(string $path): void
    {
        if (!is_file($path)) {
            return;
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }

        foreach ($lines as $line) {
            $line = trim($line);

            // Skip blank lines and comments.
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $equalsPos = strpos($line, '=');
            if ($equalsPos === false) {
                continue;
            }

            $key = trim(substr($line, 0, $equalsPos));
            $value = trim(substr($line, $equalsPos + 1));

            // Strip optional surrounding quotes.
            if (strlen($value) >= 2) {
                $first = $value[0];
                $last = $value[strlen($value) - 1];
                if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                    $value = substr($value, 1, -1);
                }
            }

            // Inline comments are only stripped inside unquoted values.
            if (isset($value[0]) && $value[0] !== '"' && $value[0] !== "'") {
                $hashPos = strpos($value, ' #');
                if ($hashPos !== false) {
                    $value = substr($value, 0, $hashPos);
                }
            }

            $this->values[$key] = $value;
        }
    }

    /**
     * Expose the loaded values as PHP constants so helpers can read them
     * quickly and reliably anywhere in the application.
     */
    public function apply(): void
    {
        foreach ($this->values as $key => $value) {
            $const = 'ENV_' . $key;
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $const) && !defined($const)) {
                define($const, $value);
            }
        }
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->values[$key] ?? $default;
    }

    public function all(): array
    {
        return $this->values;
    }
}