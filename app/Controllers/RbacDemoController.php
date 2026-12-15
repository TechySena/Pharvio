<?php

declare(strict_types=1);

namespace Pharvio\Controllers;

use Pharvio\Core\Auth;

/**
 * Development-only routes used to PROVE RBAC works (Phase 3 acceptance).
 *
 * These mirror how every later module will guard its actions:
 *  - requireAuth()           → any logged-in user
 *  - requireRole(...)        → specific role slug(s)
 *  - requirePermission(...)  → specific permission slug(s)
 *  - route middleware        → [RoleMiddleware::class, [...slugs]]
 */
final class RbacDemoController extends BaseController
{
    public function anyLoggedIn(): void
    {
        requireAuth();
        $this->render('Any logged-in user can view this page.', $this->currentUserInfo());
    }

    public function managerOnly(): void
    {
        requireRole('pharmacy_manager', 'super_admin');
        $this->render('Only the Pharmacy Manager (or Super Admin) can view this page.', $this->currentUserInfo());
    }

    public function pharmacistOnly(): void
    {
        requireRole('pharmacist', 'super_admin');
        $this->render('Only the Pharmacist can view this page.', $this->currentUserInfo());
    }

    public function mustHavePermission(): void
    {
        requirePermission('view-reports');
        $this->render('Only users with the "view-reports" permission can view this page.', $this->currentUserInfo());
    }

    private function currentUserInfo(): array
    {
        return [
            'user' => Auth::user(),
            'role' => Auth::role(),
            'permissions' => Auth::permissions(),
        ];
    }

    private function render(string $message, array $extra): void
    {
        $this->view('demo.rbac', [
            'title' => 'RBAC Demo — ' . APP_NAME,
            'page' => 'dashboard',
            'message' => $message,
            'user' => $extra['user'],
            'role' => $extra['role'],
            'permissions' => $extra['permissions'],
        ]);
    }
}