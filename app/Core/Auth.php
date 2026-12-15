<?php

declare(strict_types=1);

namespace Pharvio\Core;

use PDO;

/**
 * Authentication & authorization facade.
 *
 * A deliberately simple static facade that wraps the current session's
 * authenticated user, enforces the idle session timeout, resolves the
 * user's role and effective permission set, and validates business-level
 * authorization rules (hasPermission / hasAnyPermission).
 *
 * Phases that add stricter, per-feature access rules should keep using
 * requireAuth() / requireRole() / requirePermission() (helpers) or the
 * AuthMiddleware / RoleMiddleware / PermissionMiddleware classes.
 */
final class Auth
{
    private static ?array $user = null;
    private static ?array $permissions = null;

    /**
     * Whether the current session holds an authenticated, non-expired user.
     */
    public static function check(): bool
    {
        if (empty($_SESSION['_auth_user_id'])) {
            return false;
        }

        if (self::sessionExpired()) {
            self::logout();
            return false;
        }

        self::touchActivity();
        return true;
    }

    /**
     * The authenticated user's id, or null.
     */
    public static function id(): ?int
    {
        return isset($_SESSION['_auth_user_id']) ? (int) $_SESSION['_auth_user_id'] : null;
    }

    /**
     * The authenticated user row (users joined with their role), or null.
     */
    public static function user(): ?array
    {
        if (self::$user !== null) {
            return self::$user;
        }

        $id = self::id();
        if ($id === null) {
            return null;
        }

        $stmt = Database::connection()->prepare(
            'SELECT u.*, r.name AS role_name, r.slug AS role_slug
               FROM users u
               JOIN roles r ON r.id = u.role_id
              WHERE u.id = ? AND u.deleted_at IS NULL
              LIMIT 1'
        );
        $stmt->execute([$id]);

        return self::$user = ($stmt->fetch() ?: null);
    }

    /**
     * Role slug of the authenticated user (e.g. "super_admin"), or null.
     */
    public static function role(): ?string
    {
        return self::user()['role_slug'] ?? null;
    }

    /**
     * All permission slugs granted to the authenticated user's role.
     */
    public static function permissions(): array
    {
        if (self::$permissions !== null) {
            return self::$permissions;
        }

        $user = self::user();
        if ($user === null) {
            return self::$permissions = [];
        }

        $stmt = Database::connection()->prepare(
            'SELECT p.slug
               FROM permissions p
               JOIN role_permissions rp ON rp.permission_id = p.id
              WHERE rp.role_id = ?
              ORDER BY p.slug'
        );
        $stmt->execute([$user['role_id']]);

        return self::$permissions = $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * Whether the authenticated user has the given permission slug.
     * Super Administrators implicitly have every permission.
     */
    public static function hasPermission(string $slug): bool
    {
        return self::hasAnyPermission($slug);
    }

    /**
     * Whether the authenticated user has any of the given permission slugs.
     */
    public static function hasAnyPermission(string ...$slugs): bool
    {
        if (self::role() === 'super_admin') {
            return true;
        }
        return count(array_intersect(self::permissions(), $slugs)) > 0;
    }

    /**
     * Whether the authenticated user's role is one of the given slugs.
     */
    public static function hasRole(string ...$slugs): bool
    {
        return in_array(self::role(), $slugs, true);
    }

    /**
     * Mark the given user id as authenticated and rotate the session id.
     */
    public static function login(int $userId): void
    {
        session_regenerate_id(true);
        $_SESSION['_auth_user_id'] = $userId;
        self::resetCaches();
        self::touchActivity();
    }

    /**
     * Destroy the session data, the session and the session cookie.
     */
    public static function logout(): void
    {
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params['path'],
                $params['domain'] ?? '',
                (bool) $params['secure'],
                (bool) $params['httponly']
            );
        }

        session_unset();
        session_destroy();
        self::resetCaches();
    }

    /**
     * True when the configured idle timeout has elapsed without activity.
     */
    private static function sessionExpired(): bool
    {
        $timeout = defined('SESSION_TIMEOUT') ? (int) SESSION_TIMEOUT : 1800;
        $last = $_SESSION['_last_activity'] ?? time();
        return (time() - $last) > $timeout;
    }

    private static function touchActivity(): void
    {
        $_SESSION['_last_activity'] = time();
    }

    private static function resetCaches(): void
    {
        self::$user = null;
        self::$permissions = null;
    }
}