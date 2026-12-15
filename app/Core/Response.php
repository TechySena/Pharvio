<?php

declare(strict_types=1);

namespace Pharvio\Core;

/**
 * Simple JSON response helper for API endpoints.
 */
final class Response
{
    public function json(mixed $data, int $statusCode = 200): void
    {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}