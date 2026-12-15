<?php
/** Change password form. Variables: $notice, $errors. */
?>
<div class="auth-form">
    <h1 class="h5 fw-semibold mb-1">Change Password</h1>
    <p class="text-muted small mb-4">Use at least 8 characters. Don't reuse your current password.</p>

    <form method="post" action="<?= e(route_url('change-password')) ?>">
        <input type="hidden" name="_csrf" value="<?= e($_SESSION['_csrf'] ?? '') ?>">

        <div class="mb-3">
            <label for="current_password" class="form-label">Current Password</label>
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-shield-lock"></i></span>
                <input type="password" class="form-control" id="current_password" name="current_password"
                       required autocomplete="current-password">
            </div>
        </div>

        <div class="mb-3">
            <label for="new_password" class="form-label">New Password</label>
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-key"></i></span>
                <input type="password" class="form-control" id="new_password" name="new_password"
                       required autocomplete="new-password">
            </div>
        </div>

        <div class="mb-4">
            <label for="confirm_password" class="form-label">Confirm New Password</label>
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-key-fill"></i></span>
                <input type="password" class="form-control" id="confirm_password" name="confirm_password"
                       required autocomplete="new-password">
            </div>
        </div>

        <button type="submit" class="btn btn-pharvio w-100 py-2">
            <i class="bi bi-check2-circle me-2"></i>Update password
        </button>
    </form>

    <div class="text-center small mt-4">
        <a href="<?= e(route_url('dashboard')) ?>">&larr; Back to dashboard</a>
    </div>
</div>