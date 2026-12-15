<?php

declare(strict_types=1);

namespace Pharvio\Core;

use Throwable;

/**
 * Centralized error and exception handling.
 *
 * In development (APP_DEBUG=true) a detailed, readable error page is shown.
 * In production a friendly generic page is rendered and details go to the log.
 */
final class ErrorHandler
{
    private bool $debug;

    public function __construct(bool $debug)
    {
        $this->debug = $debug;
    }

    public function register(): void
    {
        error_reporting(E_ALL);
        ini_set('display_errors', $this->debug ? '1' : '0');
        ini_set('log_errors', '1');
        ini_set('error_log', LOG_PATH . DIRECTORY_SEPARATOR . 'php-error.log');

        set_error_handler([$this, 'handleError']);
        set_exception_handler([$this, 'handleException']);
    }

    public function handleError(int $severity, string $message, string $file, int $line): bool
    {
        // Silenced with @ - ignore.
        if (!(error_reporting() & $severity)) {
            return true;
        }

        throw new \ErrorException($message, 0, $severity, $file, $line);
    }

    public function handleException(Throwable $e): void
    {
        $this->log($e);

        http_response_code(500);

        if ($this->debug) {
            $this->renderDebug($e);
        } else {
            $this->renderProduction();
        }

        exit;
    }

    private function log(Throwable $e): void
    {
        $message = sprintf(
            "[%s] %s in %s:%d\nStack trace:\n%s\n",
            date('Y-m-d H:i:s'),
            $e->getMessage(),
            $e->getFile(),
            $e->getLine(),
            $e->getTraceAsString()
        );

        @file_put_contents(
            LOG_PATH . DIRECTORY_SEPARATOR . 'app-error.log',
            $message,
            FILE_APPEND | LOCK_EX
        );
    }

    private function renderDebug(Throwable $e): void
    {
        $title = get_class($e);
        $message = $e->getMessage();
        $file = $e->getFile();
        $line = $e->getLine();
        $trace = $e->getTraceAsString();
        $appName = APP_NAME;

        include VIEWS_PATH . '/errors/exception.php';
    }

    private function renderProduction(): void
    {
        http_response_code(500);
        $appName = APP_NAME;
        include VIEWS_PATH . '/errors/500.php';
    }
}