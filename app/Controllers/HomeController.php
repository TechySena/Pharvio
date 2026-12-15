<?php

declare(strict_types=1);

namespace Pharvio\Controllers;

use Pharvio\Core\Auth;

/**
 * Homepage / landing controller.
 *
 * / directs unauthenticated visitors to the login page and authenticated
 * users to the dashboard. The Phase 1 welcome page remains available via
 * resources/views/home.php for reference and proof of the foundation.
 */
final class HomeController extends BaseController
{
    public function index(): void
    {
        if (!Auth::check()) {
            $this->redirect('login');
        }

        $this->redirect('dashboard');
    }
}