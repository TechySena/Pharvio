<?php

declare(strict_types=1);

/**
 * Global helper functions.
 *
 * Deliberately declared in the global namespace so they can be called from
 * any controller, service, model or view without importing namespaces.
 *
 *  - base_url()   → base application URL (http://localhost/pharvio)
 *  - asset_url()  → public asset URL
 *  - route_url()  → application route URL
 *  - e()          → HTML-safe output escaping (XSS protection)
 *  - money()      → Ghana Cedi formatting
 *  - view()       → renders a view inside a layout
 */

/**
 * The base application URL, e.g. http://localhost/pharvio
 */
function base_url(string $path = ''): string
{
    $base = defined('APP_URL') && APP_URL !== '' ? APP_URL : '';
    if ($path === '') {
        return $base;
    }
    return $base . '/' . ltrim($path, '/');
}

/**
 * URL for a public asset, e.g. asset_url('css/style.css')
 */
function asset_url(string $path = ''): string
{
    return base_url('public/' . ltrim($path, '/'));
}

/**
 * URL for an application route, e.g. route_url('dashboard')
 */
function route_url(string $path = ''): string
{
    return base_url($path);
}

/**
 * Escape output for safe display in HTML (XSS protection).
 */
function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/**
 * Relative route path of the current request (base-path stripped).
 * Example: /pharvio/dashboard → /dashboard
 */
function route_path(): string
{
    $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
    $base = parse_url(defined('APP_URL') && APP_URL !== '' ? APP_URL : '', PHP_URL_PATH) ?: '';

    if ($base !== '' && $base !== '/' && str_starts_with($uri, $base)) {
        $uri = substr($uri, strlen($base));
    }

    return '/' . ltrim($uri, '/');
}

/**
 * Whether the current request targets the JSON API.
 */
function request_is_api(): bool
{
    return str_starts_with(route_path(), '/api/');
}

/**
 * Send a 302 redirect to a route and stop execution.
 */
function redirect(string $path): void
{
    header('Location: ' . route_url($path), true, 302);
    exit;
}

/**
 * Register a one-shot flash message for the next request.
 */
function flash_set(string $key, mixed $value): void
{
    $_SESSION['_flash'][$key] = $value;
}

/**
 * Check whether a one-shot flash message exists.
 */
function flash_has(string $key): bool
{
    return isset($_SESSION['_flash'][$key]);
}

/**
 * Read and consume a one-shot flash message.
 */
function flash_get(string $key, mixed $default = null): mixed
{
    if (!isset($_SESSION['_flash'][$key])) {
        return $default;
    }
    $value = $_SESSION['_flash'][$key];
    unset($_SESSION['_flash'][$key]);
    return $value;
}

/**
 * Abort with a 403 Forbidden page if the session is not authenticated.
 */
function requireAuth(): void
{
    if (!\Pharvio\Core\Auth::check()) {
        if (request_is_api()) {
            response()->json(['success' => false, 'message' => 'Authentication required.'], 401);
        }
        $_SESSION['_intended'] = route_path();
        redirect('login');
    }
}

/**
 * Abort with an HTTP error page and stop execution (delegates to Router).
 */
function abort(int $code, string $message = ''): void
{
    \Pharvio\Core\Router::abort($code, $message);
}

/**
 * Abort with a 403 Forbidden page unless the user's role is allowed.
 */
function requireRole(string ...$slugs): void
{
    requireAuth();
    if (!\Pharvio\Core\Auth::hasRole(...$slugs)) {
        abort(403, 'You do not have permission to view this page.');
    }
}

/**
 * Abort with a 403 Forbidden page unless the user has the permission.
 */
function requirePermission(string $slug): void
{
    requireAuth();
    if (!\Pharvio\Core\Auth::hasPermission($slug)) {
        abort(403, 'You do not have permission to view this page.');
    }
}

/**
 * Format a number as Ghana Cedi money, e.g. ¢1,250.00
 */
function money(mixed $value): string
{
    $amount = is_numeric($value) ? (float) $value : 0.0;
    return '¢' . number_format($amount, 2);
}

/**
 * Render a named view inside the default layout.
 *
 * Example: view('dashboard.index', ['title' => 'Dashboard'])
 */
function view(string $view, array $data = [], array $options = []): void
{
    $file = VIEWS_PATH . DIRECTORY_SEPARATOR . str_replace('.', DIRECTORY_SEPARATOR, $view) . '.php';

    if (!is_file($file)) {
        throw new \RuntimeException("View not found: $view");
    }

    // Extract data into the view's local scope.
    extract($data, EXTR_SKIP);

    $layout = array_key_exists('layout', $options) ? $options['layout'] : 'layouts/app.php';

    // Capture the inner view.
    ob_start();
    include $file;
    $content = ob_get_clean();

    // `layout => null` renders the view standalone (no layout chrome),
    // e.g. the printable receipt.
    if ($layout === null) {
        echo $content;
        return;
    }

    $layoutPath = VIEWS_PATH . DIRECTORY_SEPARATOR . $layout;
    include $layoutPath;
}