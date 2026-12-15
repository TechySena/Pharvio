<?php

declare(strict_types=1);

namespace Pharvio\Core;

use RuntimeException;

/**
 * Minimal, clean native-PHP router.
 *
 * Routes are registered in routes/web.php and routes/api.php using static
 * methods that mirror the HTTP verbs. Matching is done against the URI
 * relative to the application base path so the app works from a subdirectory.
 */
final class Router
{
    private static array $webRoutes = [];
    private static array $apiRoutes = [];
    private static string $basePath = '';

    public static function setBasePath(string $basePath): void
    {
        self::$basePath = $basePath;
    }

    /**
     * Register a web route.
     */
    public static function web(string $method, string $uri, callable|array $handler, array $middleware = []): void
    {
        self::$webRoutes[strtoupper($method)][$uri] = ['handler' => $handler, 'middleware' => $middleware];
    }

    public static function get(string $uri, callable|array $handler, array $middleware = []): void
    {
        self::web('GET', $uri, $handler, $middleware);
    }

    public static function post(string $uri, callable|array $handler, array $middleware = []): void
    {
        self::web('POST', $uri, $handler, $middleware);
    }

    public static function put(string $uri, callable|array $handler, array $middleware = []): void
    {
        self::web('PUT', $uri, $handler, $middleware);
    }

    public static function delete(string $uri, callable|array $handler, array $middleware = []): void
    {
        self::web('DELETE', $uri, $handler, $middleware);
    }

    public static function any(string $uri, callable|array $handler, array $middleware = []): void
    {
        self::web('GET', $uri, $handler, $middleware);
        self::web('POST', $uri, $handler, $middleware);
    }

    /**
     * Register an API route.
     */
    public static function api(string $method, string $uri, callable|array $handler, array $middleware = []): void
    {
        self::$apiRoutes[strtoupper($method)][$uri] = ['handler' => $handler, 'middleware' => $middleware];
    }

    /**
     * Dispatch the current request to the matching route.
     */
    public static function dispatch(string $method, string $uri, bool $isApi = false): void
    {
        $table = $isApi ? self::$apiRoutes : self::$webRoutes;
        $method = strtoupper($method);

        $path = self::normalize($uri);
        $params = [];

        if (isset($table[$method])) {
            foreach ($table[$method] as $route => $routeConfig) {
                $pattern = self::patternFor($route);
                if (preg_match($pattern, $path, $matches)) {
                    array_shift($matches);
                    $params = $matches;
                    $routeConfig['route'] = $route;
                    self::run($routeConfig, $params);
                    return;
                }
            }
        }

        self::abort(404, 'Page not found.');
    }

    /**
     * Convert a route pattern with {param} placeholders to a regex.
     */
    private static function patternFor(string $route): string
    {
        $route = self::normalize($route);
        $route = preg_replace('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', '(?P<$1>[^/]+)', $route);
        return '#^' . $route . '$#';
    }

    private static function normalize(string $uri): string
    {
        $uri = '/' . trim($uri, '/');
        return $uri === '/' ? '/' : rtrim($uri, '/');
    }

    private static function run(array $config, array $params): void
    {
        // Run middleware chain (simple sequential execution).
        foreach ($config['middleware'] as $mw) {
            $instance = null;

            if (is_string($mw) && class_exists($mw)) {
                $instance = new $mw();
            } elseif (is_array($mw) && isset($mw[0]) && class_exists($mw[0])) {
                $instance = new $mw[0](...($mw[1] ?? []));
            }

            if ($instance !== null && method_exists($instance, 'handle')) {
                if ($instance->handle() === false) {
                    return;
                }
            }
        }

        $handler = $config['handler'];

        $args = array_values($params);

        if (is_callable($handler)) {
            call_user_func_array($handler, $args);
            return;
        }

        if (is_array($handler) && count($handler) === 2) {
            [$class, $method] = $handler;
            $controller = new $class();
            if (!method_exists($controller, $method)) {
                throw new RuntimeException("Handler method missing: $class::$method");
            }
            call_user_func_array([$controller, $method], $args);
            return;
        }

        throw new RuntimeException('Invalid route handler for: ' . ($config['route'] ?? 'unknown'));
    }

    /**
     * Abort with a clean error page.
     */
    public static function abort(int $code, string $message = ''): void
    {
        http_response_code($code);

        $title = match ($code) {
            403 => 'Forbidden',
            404 => 'Page Not Found',
            500 => 'Internal Server Error',
            default => 'Error',
        };

        // API calls always get a JSON response, never an HTML error page.
        if (\request_is_api()) {
            response()->json([
                'success' => false,
                'message' => $message !== '' ? $message : $title,
                'data'    => null,
            ], $code);
        }

        $appName = APP_NAME;
        $viewPath = match ($code) {
            403 => VIEWS_PATH . '/errors/403.php',
            404 => VIEWS_PATH . '/errors/404.php',
            default => VIEWS_PATH . '/errors/500.php',
        };

        if (is_file($viewPath)) {
            include $viewPath;
        } else {
            echo "<html><body><h1>{$title}</h1><p>" . htmlspecialchars($message) . "</p></body></html>";
        }
        exit;
    }
}