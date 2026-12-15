<?php

declare(strict_types=1);

namespace Pharvio\Middleware;

use Pharvio\Core\Auth;

/**
 * Guards a route so only sessions whose role is in the allowed list may
 * proceed. Configure with allowed role slugs, e.g.:
 *
 *     [RoleMiddleware::class, ['super_admin', 'pharmacy_manager']]
 */
final class RoleMiddleware
{
    public function __construct(private array $roles = [])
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

        if (!Auth::hasRole(...$this->roles)) {
            abort(403, 'You do not have permission to view this page.');
        }
        return true;
    }
}