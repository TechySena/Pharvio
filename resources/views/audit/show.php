<?php
/** Single audit entry detail — before/after JSON snapshots decoded. */
$log = $log ?? [];
$row = static function (string $label, string $value): void { ?>
    <div class="row py-2 border-bottom">
        <dt class="col-4 text-muted small"><?= e($label) ?></dt>
        <dd class="col-8 mb-0"><?= $value ?></dd>
    </div>
<?php }; ?>
<div class="row">
    <div class="col-lg-6">
        <div class="card mb-3">
            <div class="card-header"><h5 class="mb-0">Entry</h5></div>
            <div class="card-body">
                <dl class="row mb-0">
                    <?php
                    $row('ID', '#' . (int) $log['id']);
                    $row('When', e(date('d M Y H:i:s', strtotime((string) $log['created_at']))));
                    $row('User', ($log['username'] ?? '') ? e($log['username'] . ($log['user_name'] ? ' (' . $log['user_name'] . ')' : '')) : '<span class="text-muted">system / unauth</span>');
                    $row('Module', e($log['module'] ?? ''));
                    $row('Action', '<span class="badge text-bg-light border text-uppercase">' . e($log['action'] ?? '') . '</span>');
                    $row('Record ID', $log['record_id'] !== null ? (int) $log['record_id'] : '—');
                    $row('Description', e((string) ($log['description'] ?? '')));
                    $row('IP address', e((string) ($log['ip_address'] ?? '—')));
                    $row('User agent', e((string) ($log['user_agent'] ?? '—')));
                    ?>
                </dl>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card mb-3">
            <div class="card-header"><h5 class="mb-0">Changes</h5></div>
            <div class="card-body">
                <h6 class="text-muted">Before</h6>
                <?php if (($log['old_decoded'] ?? []) !== []): ?>
                    <pre class="small bg-light p-2 rounded mb-3"><?= e(json_encode($log['old_decoded'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) ?></pre>
                <?php else: ?>
                    <p class="text-muted small">—</p>
                <?php endif; ?>
                <h6 class="text-muted">After</h6>
                <?php if (($log['new_decoded'] ?? []) !== []): ?>
                    <pre class="small bg-light p-2 rounded mb-0"><?= e(json_encode($log['new_decoded'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) ?></pre>
                <?php else: ?>
                    <p class="text-muted small">—</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
<a href="<?= e(route_url('audit')) ?>" class="btn btn-outline-secondary">
    <i class="bi bi-arrow-left me-1"></i>Back to Audit Logs
</a>