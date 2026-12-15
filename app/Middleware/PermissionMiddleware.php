<?php

declare(strict_types=1);

namespace Pharvio\Middleware;

use Pharvio\Core\Auth;

/**
 * Guards a route so only sessions with the given permission may proceed.
 * Configure with permission slugs, e.g.:
 *
 *     [PermissionMiddleware::class, ['view_reports']]
 */
final class PermissionMiddleware
{
    public function __construct(private array $permissions = [])
    {
    }

    public function handle(): bool
    {
        if (!Auth::check()) {
            if (request_is_api()) {
                response()->json(['success' => false, 'message' => 'Authentication required.'], 401);
            }
            $_SESSION['_intended'] = route_path();
            redirect('login');
        }

        if (!Auth::hasAnyPermission(...$this->permissions)) {
            abort(403, 'You do not have permission to view this page.');
        }
        return true;
    }
}