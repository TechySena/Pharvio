<?php

declare(strict_types=1);

namespace Pharvio\Controllers;

use Pharvio\Core\Auth;
use Pharvio\Core\Database;
use Pharvio\Services\AuditLogService;
use Pharvio\Services\SettingService;

/**
 * Settings & Users (Phase 16).
 *
 * Two modules behind one System section:
 *   settings      → view-settings / manage-settings
 *   users & roles → view-users / create-user / edit-user / delete-user / change-user-password
 *
 * Every mutating action enforces CSRF and writes an audit log entry.
 */
final class SettingsController extends BaseController
{
    private const PASSWORD_MIN_LENGTH = 8;

    // -------------------------------------------------------------- settings

    public function index(): void
    {
        requirePermission('view-settings');

        $this->view('settings.index', [
            'title'      => 'Settings — ' . APP_NAME,
            'page'       => 'settings',
            'pageTitle'  => 'Settings',
            'settings'   => SettingService::all(),
            'canEdit'    => Auth::hasPermission('manage-settings'),
            'success'    => flash_get('success'),
            'errors'     => flash_get('validation_errors', []),
            'old'        => $_SESSION['_old'] ?? [],
        ]);
        unset($_SESSION['_old']);
    }

    public function save(): void
    {
        requirePermission('manage-settings');
        $this->requireCsrf();

        // Whitelist-only: unknown keys are ignored by SettingService.
        $pairs = [];
        foreach (SettingService::EDITABLE as $key) {
            if (array_key_exists($key, $_POST)) {
                $pairs[$key] = trim((string) $_POST[$key]);
            }
        }

        if ($pairs === []) {
            flash_set('validation_errors', ['No editable settings were submitted.']);
            $this->redirect('settings');
        }

        $before = [];
        foreach (array_keys($pairs) as $key) {
            $before[$key] = (string) SettingService::get($key, '');
        }

        SettingService::saveMany($pairs);
        AuditLogService::log('update', 'settings', null, 'System settings updated', $before, $pairs);

        flash_set('success', 'Settings saved.');
        $this->redirect('settings');
    }

    // ------------------------------------------------------------- users

    public function users(): void
    {
        requirePermission('view-users');

        $pdo = Database::connection();
        $users = $pdo->query(
            'SELECT u.id, u.name, u.username, u.email, u.status, u.last_login_at,
                    u.role_id, u.must_change_password, u.created_at,
                    r.name AS role_name, r.slug AS role_slug
               FROM users u
               JOIN roles r ON r.id = u.role_id
              WHERE u.deleted_at IS NULL
              ORDER BY u.id ASC'
        )->fetchAll(\PDO::FETCH_ASSOC);

        $this->view('settings.users', [
            'title'      => 'Users & Roles — ' . APP_NAME,
            'page'       => 'users',
            'pageTitle'  => 'Users & Roles',
            'users'      => $users,
            'roles'      => $pdo->query('SELECT id, name, slug FROM roles ORDER BY id ASC')->fetchAll(\PDO::FETCH_ASSOC),
            'me'         => Auth::id(),
            'canCreate'  => Auth::hasPermission('create-user'),
            'canEdit'    => Auth::hasPermission('edit-user'),
            'canDelete'  => Auth::hasPermission('delete-user'),
            'canSetPassword' => Auth::hasPermission('change-user-password'),
            'success'    => flash_get('success'),
            'errors'     => flash_get('validation_errors', []),
            'old'        => $_SESSION['_old'] ?? [],
        ]);
        unset($_SESSION['_old']);
    }

    public function storeUser(): void
    {
        requirePermission('create-user');
        $this->requireCsrf();

        $data = $this->collectUserData();
        $errors = $this->validateUser($data, 0);

        if ($errors !== []) {
            $_SESSION['_old'] = $data;
            flash_set('validation_errors', $errors);
            $this->redirect('settings/users');
        }

        $pdo = Database::connection();
        $stmt = $pdo->prepare(
            'INSERT INTO users (role_id, name, username, email, password, status, must_change_password)
             VALUES (?, ?, ?, ?, ?, ?, 1)'
        );
        $stmt->execute([
            (int) $data['role_id'],
            $data['name'],
            $data['username'],
            $data['email'],
            password_hash($data['password'], PASSWORD_BCRYPT),
            $data['status'],
        ]);
        $id = (int) $pdo->lastInsertId();

        AuditLogService::log('create', 'users', $id, 'User created: ' . $data['username'], [], $data);

        flash_set('success', 'User "' . $data['username'] . '" created.');
        $this->redirect('settings/users');
    }

    public function updateUser(int $id): void
    {
        requirePermission('edit-user');
        $this->requireCsrf();

        if ($id < 1) {
            $this->redirect('settings/users');
        }

        $data = $this->collectUserData(false);
        $errors = $this->validateUser($data, $id);

        if ($errors !== []) {
            $_SESSION['_old'] = $data;
            flash_set('validation_errors', $errors);
            $this->redirect('settings/users');
        }

        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? AND deleted_at IS NULL');
        $stmt->execute([$id]);
        $existing = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($existing === false) {
            flash_set('error', 'User not found.');
            $this->redirect('settings/users');
        }

        // Never allow the last active Super Administrator to be demoted or suspended.
        if ($this->isOnlyActiveSuperAdmin($id) && ((int) $data['role_id'] !== (int) $existing['role_id'] || $data['status'] !== 'active')) {
            $_SESSION['_old'] = $data;
            flash_set('validation_errors', ['The last active Super Administrator cannot be demoted or suspended.']);
            $this->redirect('settings/users');
        }

        $stmt = $pdo->prepare(
            'UPDATE users SET role_id = ?, name = ?, username = ?, email = ?, status = ? WHERE id = ?'
        );
        $stmt->execute([(int) $data['role_id'], $data['name'], $data['username'], $data['email'], $data['status'], $id]);

        AuditLogService::log('update', 'users', $id, 'User updated: ' . $data['username'], $this->reshape($existing), $this->reshape($data));

        flash_set('success', 'User updated.');
        $this->redirect('settings/users');
    }

    public function changeUserPassword(int $id): void
    {
        requirePermission('change-user-password');
        $this->requireCsrf();

        $password = (string) ($_POST['password'] ?? '');
        if ($id < 1 || strlen($password) < self::PASSWORD_MIN_LENGTH) {
            flash_set('validation_errors', ['Password must be at least ' . self::PASSWORD_MIN_LENGTH . ' characters long.']);
            $this->redirect('settings/users');
        }

        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT username FROM users WHERE id = ? AND deleted_at IS NULL');
        $stmt->execute([$id]);
        $username = $stmt->fetchColumn();
        if ($username === false) {
            flash_set('error', 'User not found.');
            $this->redirect('settings/users');
        }

        $stmt = $pdo->prepare('UPDATE users SET password = ?, must_change_password = 1 WHERE id = ? AND deleted_at IS NULL');
        $stmt->execute([password_hash($password, PASSWORD_BCRYPT), $id]);

        AuditLogService::log('password_reset', 'users', $id, 'Password reset for ' . $username);

        flash_set('success', 'Password reset for ' . $username . '. They must change it on next login.');
        $this->redirect('settings/users');
    }

    public function deleteUser(int $id): void
    {
        requirePermission('delete-user');
        $this->requireCsrf();

        if ($id < 1) {
            $this->redirect('settings/users');
        }

        if ($id === Auth::id()) {
            flash_set('validation_errors', ['You cannot delete your own account.']);
            $this->redirect('settings/users');
        }

        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT id, username, role_id, status FROM users WHERE id = ? AND deleted_at IS NULL');
        $stmt->execute([$id]);
        $user = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($user === false) {
            flash_set('error', 'User not found.');
            $this->redirect('settings/users');
        }

        if ($this->isOnlyActiveSuperAdmin($id)) {
            flash_set('validation_errors', ['The last active Super Administrator cannot be deleted.']);
            $this->redirect('settings/users');
        }

        $stmt = $pdo->prepare("UPDATE users SET deleted_at = NOW(), status = 'suspended' WHERE id = ?");
        $stmt->execute([$id]);

        AuditLogService::log('delete', 'users', $id, 'User soft-deleted: ' . $user['username'], $user, []);

        flash_set('success', 'User deleted.');
        $this->redirect('settings/users');
    }

    // --------------------------------------------------------------- helpers

    private function collectUserData(bool $withPassword = true): array
    {
        return [
            'role_id'  => (int) ($_POST['role_id'] ?? 0),
            'name'     => trim((string) ($_POST['name'] ?? '')),
            'username' => trim((string) ($_POST['username'] ?? '')),
            'email'    => trim((string) ($_POST['email'] ?? '')),
            'status'   => in_array($_POST['status'] ?? '', ['active', 'suspended'], true) ? $_POST['status'] : 'active',
            'password' => $withPassword ? (string) ($_POST['password'] ?? '') : '',
        ];
    }

    private function validateUser(array $data, int $ignoreId): array
    {
        $errors = [];
        if ($data['role_id'] < 1) {
            $errors[] = 'Please choose a role.';
        }
        if ($data['name'] === '') {
            $errors[] = 'Name is required.';
        } elseif (mb_strlen($data['name']) > 100) {
            $errors[] = 'Name must be 100 characters or fewer.';
        }
        if ($data['username'] === '') {
            $errors[] = 'Username is required.';
        } elseif (!preg_match('/^[a-zA-Z0-9._-]{3,50}$/', $data['username'])) {
            $errors[] = 'Username must be 3–50 characters (letters, digits, . _ -).';
        } elseif ($this->usernameTaken($data['username'], $ignoreId)) {
            $errors[] = 'That username is already in use.';
        }
        if ($data['email'] !== '' && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Please enter a valid email address.';
        } elseif ($data['email'] !== '' && $this->emailTaken($data['email'], $ignoreId)) {
            $errors[] = 'That email address is already in use.';
        }
        if (isset($data['password']) && $data['password'] !== '' && strlen($data['password']) < self::PASSWORD_MIN_LENGTH) {
            $errors[] = 'Password must be at least ' . self::PASSWORD_MIN_LENGTH . ' characters long.';
        }
        return $errors;
    }

    private function usernameTaken(string $username, int $ignoreId): bool
    {
        $stmt = Database::connection()->prepare(
            'SELECT 1 FROM users WHERE username = ? AND deleted_at IS NULL AND id <> ? LIMIT 1'
        );
        $stmt->execute([$username, $ignoreId]);
        return (bool) $stmt->fetch();
    }

    private function emailTaken(string $email, int $ignoreId): bool
    {
        $stmt = Database::connection()->prepare(
            'SELECT 1 FROM users WHERE email = ? AND deleted_at IS NULL AND id <> ? LIMIT 1'
        );
        $stmt->execute([$email, $ignoreId]);
        return (bool) $stmt->fetch();
    }

    private function isOnlyActiveSuperAdmin(int $userId): bool
    {
        $stmt = Database::connection()->prepare(
            'SELECT COUNT(*) FROM users u
              JOIN roles r ON r.id = u.role_id
             WHERE r.slug = "super_admin" AND u.status = "active" AND u.deleted_at IS NULL'
        );
        $stmt->execute();
        $count = (int) $stmt->fetchColumn();

        $stmt = Database::connection()->prepare(
            'SELECT COUNT(*) FROM users u
              JOIN roles r ON r.id = u.role_id
             WHERE u.id = ? AND r.slug = "super_admin" AND u.status = "active" AND u.deleted_at IS NULL'
        );
        $stmt->execute([$userId]);
        $isAdmin = (int) $stmt->fetchColumn() === 1;

        return $isAdmin && $count === 1;
    }

    private function reshape(array $row): array
    {
        $pick = ['role_id', 'name', 'username', 'email', 'status'];
        $out = [];
        foreach ($pick as $key) {
            if (array_key_exists($key, $row)) {
                $out[$key] = (string) ($row[$key] ?? '');
            }
        }
        return $out;
    }

    private function requireCsrf(): void
    {
        $csrf = (string) ($_POST['_csrf'] ?? '');
        if (!hash_equals((string) ($_SESSION['_csrf'] ?? ''), $csrf)) {
            abort(403, 'Invalid or expired security token. Please go back and try again.');
        }
    }
}