<?php
/** Login form. Variables: $old (username), $error. */
$username = isset($old['username']) ? (string) $old['username'] : '';
?>
<div class="auth-form">
    <p class="text-center text-muted small mb-4">Sign in to your account to continue.</p>

    <form method="post" action="<?= e(route_url('login')) ?>" autocomplete="on">
        <input type="hidden" name="_csrf" value="<?= e($_SESSION['_csrf'] ?? '') ?>">

        <div class="mb-3">
            <label for="username" class="form-label">Username or Email</label>
            <div class="input-group has-validation">
                <span class="input-group-text"><i class="bi bi-person"></i></span>
                <input type="text" class="form-control" id="username" name="username"
                       value="<?= e($username) ?>" placeholder="admin" required autofocus autocomplete="username">
            </div>
        </div>

        <div class="mb-3">
            <label for="password" class="form-label">Password</label>
            <div class="input-group has-validation">
                <span class="input-group-text"><i class="bi bi-key"></i></span>
                <input type="password" class="form-control" id="password" name="password"
                       placeholder="••••••••" required autocomplete="current-password">
            </div>
        </div>

        <button type="submit" class="btn btn-pharvio w-100 py-2">
            <i class="bi bi-box-arrow-in-right me-2"></i>Sign in
        </button>
    </form>

    <div class="text-center small text-muted mt-4 border-top pt-3">
        &copy; <?= date('Y') ?> <?= e(APP_NAME) ?> — Pharmacy Management &amp; POS
    </div>
</div>