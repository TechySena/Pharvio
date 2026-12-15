<?php

declare(strict_types=1);

namespace Pharvio\Controllers;

use Pharvio\Core\Auth;
use Pharvio\Services\AuditLogService;

/**
 * Handles login, logout and password change flows.
 *
 * Security measures applied here:
 *  - CSRF validation on every POST
 *  - password_hash() / password_verify() (never plain text)
 *  - generic "Invalid credentials" message (no user enumeration)
 *  - account status check (active / suspended)
 *  - failed-attempt throttling with temporary lockout
 *  - session id regeneration on login & password change
 *  - audit logging for logins, failures, lockouts and password changes
 */
final class AuthController extends BaseController
{
    private const MAX_LOGIN_ATTEMPTS = 5;
    private const LOCK_MINUTES = 15;
    private const PASSWORD_MIN_LENGTH = 8;

    // ----------------------------------------------------------------- GET /login
    public function showLogin(): void
    {
        if (Auth::check()) {
            $this->redirect('dashboard');
        }

        $this->view('auth.login', [
            'title' => 'Log In — ' . APP_NAME,
            'layout' => 'layouts/auth.php',
            'error' => flash_get('error'),
            'old' => ['username' => $_POST['username'] ?? ''],
        ], ['layout' => 'layouts/auth.php']);
    }

    // ----------------------------------------------------------------- POST /login
    public function login(): void
    {
        if (Auth::check()) {
            $this->redirect('dashboard');
        }

        $identifier = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $csrf = (string) ($_POST['_csrf'] ?? '');

        if (!hash_equals((string) ($_SESSION['_csrf'] ?? ''), $csrf)) {
            AuditLogService::log('login_csrf_fail', 'auth', null, 'CSRF mismatch during login');
            $this->refuse('auth.login', 'Invalid or expired security token. Please try again.', ['username' => $identifier]);
        }

        if ($identifier === '' || $password === '') {
            $this->refuse('auth.login', 'Please enter both your username and password.', ['username' => $identifier]);
        }

        $pdo = \Pharvio\Core\Database::connection();

        // Identify the account by username OR email (email login supported).
        $stmt = $pdo->prepare(
            'SELECT * FROM users
              WHERE (username = ? OR email = ?) AND deleted_at IS NULL
              LIMIT 1'
        );
        $stmt->execute([$identifier, $identifier]);
        $user = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$user) {
            AuditLogService::log('failed_login', 'auth', null, 'No account for identifier: ' . $identifier);
            $this->refuse('auth.login', 'Invalid credentials.', ['username' => $identifier]);
        }

        // Account status guard.
        if ($user['status'] !== 'active') {
            AuditLogService::log('login_blocked', 'auth', (int) $user['id'], 'Login blocked: account is ' . $user['status']);
            $this->refuse('auth.login', 'Your account is not active. Contact an administrator.', ['username' => $identifier]);
        }

        // Temporary lockout active?
        if ($user['locked_until'] !== null && strtotime((string) $user['locked_until']) > time()) {
            AuditLogService::log('login_locked', 'auth', (int) $user['id'], 'Login attempt during lockout');
            $minutes = ceil((strtotime((string) $user['locked_until']) - time()) / 60);
            $this->refuse('auth.login', "Too many failed attempts. Account is locked — try again in {$minutes} minute(s).", ['username' => $identifier]);
        }

        // Password verification.
        if (!password_verify($password, $user['password'])) {
            $this->recordFailedAttempt($pdo, $user);
            AuditLogService::log('failed_login', 'auth', (int) $user['id'], 'Invalid password for ' . $user['username']);
            $this->refuse('auth.login', 'Invalid credentials.', ['username' => $identifier]);
        }

        // Clear the lockout counters and mark login success.
        $stmt = $pdo->prepare('UPDATE users SET failed_attempts = 0, locked_until = NULL, last_login_at = NOW(), last_login_ip = ? WHERE id = ?');
        $stmt->execute([$_SERVER['REMOTE_ADDR'] ?? null, (int) $user['id']]);

        Auth::login((int) $user['id']);
        AuditLogService::log('login', 'auth', (int) $user['id'], 'User ' . $user['username'] . ' logged in');

        if ((int) $user['must_change_password'] === 1) {
            flash_set('info', 'For security, you must change your password before continuing.');
            $this->redirect('change-password');
        }

        $this->redirectToIntended();
    }

    // ----------------------------------------------------------------- POST /logout
    public function logout(): void
    {
        $csrf = (string) ($_POST['_csrf'] ?? '');
        if (hash_equals((string) ($_SESSION['_csrf'] ?? ''), $csrf)) {
            $user = Auth::user();
            AuditLogService::log('logout', 'auth', Auth::id(), 'User logged out');
        }
        Auth::logout();
        flash_set('success', 'You have been logged out.');
        $this->redirect('login');
    }

    // ----------------------------------------------------------------- GET /change-password
    public function showChangePassword(): void
    {
        $this->view('auth.change_password', [
            'title' => 'Change Password — ' . APP_NAME,
            'layout' => 'layouts/auth.php',
            'notice' => flash_get('info'),
            'errors' => [],
        ], ['layout' => 'layouts/auth.php']);
    }

    // ----------------------------------------------------------------- POST /change-password
    public function changePassword(): void
    {
        $csrf = (string) ($_POST['_csrf'] ?? '');
        if (!hash_equals((string) ($_SESSION['_csrf'] ?? ''), $csrf)) {
            $this->view('auth.change_password', [
                'title' => 'Change Password — ' . APP_NAME,
                'layout' => 'layouts/auth.php',
                'notice' => flash_get('info'),
                'errors' => ['Invalid or expired security token. Please try again.'],
            ], ['layout' => 'layouts/auth.php']);
            exit;
        }

        $current = (string) ($_POST['current_password'] ?? '');
        $new = (string) ($_POST['new_password'] ?? '');
        $confirm = (string) ($_POST['confirm_password'] ?? '');

        $errors = [];
        if ($new === '' || $confirm === '' || $current === '') {
            $errors[] = 'All fields are required.';
        }
        if (strlen($new) < self::PASSWORD_MIN_LENGTH) {
            $errors[] = 'New password must be at least ' . self::PASSWORD_MIN_LENGTH . ' characters long.';
        }
        if ($new !== $confirm) {
            $errors[] = 'New password and confirmation do not match.';
        }

        $user = Auth::user();
        if ($user === null) {
            requireAuth();
        }

        if ($errors === [] && !password_verify($current, $user['password'])) {
            $errors[] = 'Your current password is incorrect.';
        }
        if ($errors === [] && password_verify($new, $user['password'])) {
            $errors[] = 'New password cannot be the same as the current password.';
        }

        if ($errors !== []) {
            $this->view('auth.change_password', [
                'title' => 'Change Password — ' . APP_NAME,
                'layout' => 'layouts/auth.php',
                'notice' => flash_get('info'),
                'errors' => $errors,
            ], ['layout' => 'layouts/auth.php']);
            exit;
        }

        $pdo = \Pharvio\Core\Database::connection();
        $newHash = password_hash($new, PASSWORD_BCRYPT);
        $stmt = $pdo->prepare('UPDATE users SET password = ?, must_change_password = 0 WHERE id = ?');
        $stmt->execute([$newHash, (int) $user['id']]);

        AuditLogService::log('password_change', 'auth', (int) $user['id'], 'Password changed');
        Auth::login((int) $user['id']); // regenerate the session id

        flash_set('success', 'Your password has been changed.');
        $this->redirect('dashboard');
    }

    // ----------------------------------------------------------------- helpers

    private function refuse(string $view, string $message, array $old): void
    {
        $this->view($view, [
            'title' => 'Log In — ' . APP_NAME,
            'layout' => 'layouts/auth.php',
            'error' => $message,
            'old' => $old,
        ], ['layout' => 'layouts/auth.php']);

        exit;
    }

    private function recordFailedAttempt(\PDO $pdo, array $user): void
    {
        $attempts = (int) $user['failed_attempts'] + 1;
        $lockedUntil = null;
        if ($attempts >= self::MAX_LOGIN_ATTEMPTS) {
            $lockedUntil = date('Y-m-d H:i:s', time() + (self::LOCK_MINUTES * 60));
        }
        $stmt = $pdo->prepare('UPDATE users SET failed_attempts = ?, locked_until = ? WHERE id = ?');
        $stmt->execute([$attempts, $lockedUntil, (int) $user['id']]);
    }

    private function redirectToIntended(): void
    {
        $intended = $_SESSION['_intended'] ?? null;
        unset($_SESSION['_intended']);

        if (is_string($intended) && $intended !== '' && $intended !== '/login') {
            $this->redirect(ltrim($intended, '/'));
        }
        $this->redirect('dashboard');
    }
}