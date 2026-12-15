<?php

declare(strict_types=1);

namespace Pharvio\Controllers;

/**
 * Base controller with common helpers shared by every controller.
 */
abstract class BaseController
{
    /**
     * Render a view inside the application layout.
     */
    protected function view(string $view, array $data = [], array $options = []): void
    {
        view($view, $data, $options);
    }

    /**
     * Send a JSON response (used by API-style controller actions).
     */
    protected function json(mixed $data, int $statusCode = 200): void
    {
        response()->json($data, $statusCode);
    }

    /**
     * Send a redirect response.
     */
    protected function redirect(string $path): void
    {
        $url = route_url($path);
        header('Location: ' . $url, true, 302);
        exit;
    }
}