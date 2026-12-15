<?php

declare(strict_types=1);

namespace Pharvio\Middleware;

use Pharvio\Core\Auth;

/**
 * Guards a route so only authenticated sessions may proceed.
 *
 * Web requests are redirected to the login page (remembering the intended
 * destination); API requests receive a clean 401 JSON response.
 */
final class AuthMiddleware
{
    public function handle(): bool
    {
        if (!Auth::check()) {
            if (request_is_api()) {
                response()->json(['success' => false, 'message' => 'Authentication required.'], 401);
            }

            $_SESSION['_intended'] = route_path();
            redirect('login');
        }
        return true;
    }
}