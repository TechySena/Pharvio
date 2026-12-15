<?php
/** Attendance day view + records. */
$date       = $date ?? date('Y-m-d');
$isToday    = $isToday ?? false;
$rows       = $rows ?? [];
$records    = $records ?? [];
$filters    = $filters ?? [];
$canManage  = $canManage ?? false;

$statusLabels = [
    'present'  => ['Present', 'bg-success'],
    'late'     => ['Late', 'bg-warning text-dark'],
    'half_day' => ['Half Day', 'bg-info text-dark'],
    'absent'   => ['Absent', 'bg-danger'],
    'on_leave' => ['On Leave', 'bg-secondary'],
];
?>
<?php $tabsActive = 'attendance'; include __DIR__ . '/../employees/_tabs.php'; ?>

<div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-2">
    <div>
        <span class="badge text-bg-pharvio"><?= count($rows) ?> employees on roster</span>
    </div>
    <a class="btn btn-sm btn-outline-secondary" href="<?= e(route_url('attendance/report')) ?>">
        <i class="bi bi-bar-chart me-1"></i>Attendance Report
    </a>
</div>

<div class="card mb-3">
    <div class="card-body py-3">
        <form method="get" action="<?= e(route_url('attendance')) ?>" class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small fw-semibold">Select date</label>
                <input type="date" name="date" value="<?= e($date) ?>" class="form-control form-control-sm">
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-semibold">Status</label>
                <select name="status" class="form-select form-select-sm">
                    <option value="">All statuses</option>
                    <?php foreach ($statusLabels as $val => $info): ?>
                        <option value="<?= e($val) ?>" <?= ($filters['status'] ?? '') === $val ? 'selected' : '' ?>><?= e($info[0]) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3 d-flex gap-2">
                <button type="submit" class="btn btn-sm btn-pharvio w-100">
                    <i class="bi bi-search me-1"></i><?= $isToday ? 'Show today' : 'View day' ?>
                </button>
                <a href="<?= e(route_url('attendance')) ?>" class="btn btn-sm btn-outline-secondary">Today</a>
            </div>
            <?php if (!$isToday): ?>
                <div class="col-md-3">
                    <span class="badge <?= $date < date('Y-m-d') ? 'bg-secondary' : 'bg-warning text-dark' ?>">
                        <?= $date < date('Y-m-d') ? 'Past day' : 'Future day' ?> — <?= e(date('d M Y', strtotime($date))) ?>
                    </span>
                </div>
            <?php endif; ?>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header bg-transparent fw-semibold small">
        <i class="bi bi-calendar-day me-1"></i> Attendance for <?= e(date('d M Y', strtotime($date))) ?>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Employee</th>
                    <th class="text-center">Clock In</th>
                    <th class="text-center">Clock Out</th>
                    <th class="text-end">Hours</th>
                    <th class="text-center">Status</th>
                    <?php if ($canManage): ?>
                        <th class="text-end">Actions</th>
                    <?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php if ($rows === []): ?>
                    <tr>
                        <td colspan="<?= $canManage ? 6 : 5 ?>" class="text-center text-muted py-4">No employees on the roster.</td>
                    </tr>
                <?php endif; ?>
                <?php foreach ($rows as $row): ?>
                    <?php $status = $row['status'] ?? 'absent'; ?>
                    <?php [$slabel, $sclass] = $statusLabels[$status] ?? [ucfirst($status), 'bg-secondary']; ?>
                    <tr>
                        <td>
                            <div class="fw-semibold"><?= e($row['name']) ?></div>
                            <div class="text-muted small"><?= e($row['employee_code']) ?> · <?= e($row['position']) ?></div>
                        </td>
                        <td class="text-center small">
                            <?= $row['clock_in'] ? e(date('H:i', strtotime($row['clock_in']))) : '—' ?>
                        </td>
                        <td class="text-center small">
                            <?= $row['clock_out'] ? e(date('H:i', strtotime($row['clock_out']))) : '—' ?>
                        </td>
                        <td class="text-end small">
                            <?= $row['hours_worked'] !== null ? number_format((float) $row['hours_worked'], 2) . ' h' : '—' ?>
                        </td>
                        <td class="text-center"><span class="badge <?= $sclass ?>"><?= e($slabel) ?></span></td>
                        <?php if ($canManage): ?>
                            <td class="text-end text-nowrap">
                                <div class="d-inline-flex gap-1 align-items-center">
                                <?php if ($isToday): ?>
                                    <?php if ($row['attendance_id'] === null || ($row['clock_out'] ?? null) !== null): ?>
                                        <form method="post" action="<?= e(route_url('attendance/clock-in')) ?>" class="d-inline">
                                            <input type="hidden" name="_csrf" value="<?= e($_SESSION['_csrf'] ?? '') ?>">
                                            <input type="hidden" name="employee_id" value="<?= (int) $row['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-success" title="Clock in">
                                                <i class="bi bi-box-arrow-in-right"></i>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if ($row['attendance_id'] !== null && ($row['clock_in'] ?? null) !== null && ($row['clock_out'] ?? null) === null): ?>
                                        <form method="post" action="<?= e(route_url('attendance/clock-out')) ?>" class="d-inline">
                                            <input type="hidden" name="_csrf" value="<?= e($_SESSION['_csrf'] ?? '') ?>">
                                            <input type="hidden" name="employee_id" value="<?= (int) $row['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-warning" title="Clock out">
                                                <i class="bi bi-box-arrow-up"></i>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <form method="post" action="<?= e(route_url('attendance/manage')) ?>" class="d-inline-flex gap-1 align-items-center">
                                    <input type="hidden" name="_csrf" value="<?= e($_SESSION['_csrf'] ?? '') ?>">
                                    <input type="hidden" name="employee_id" value="<?= (int) $row['id'] ?>">
                                    <input type="hidden" name="date" value="<?= e($date) ?>">
                                    <select name="status" class="form-select form-select-sm" style="width:auto">
                                        <?php foreach ($statusLabels as $val => $info): ?>
                                            <option value="<?= e($val) ?>" <?= $status === $val ? 'selected' : '' ?>><?= e($info[0]) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <input type="text" name="notes" class="form-control form-control-sm" style="width:110px"
                                           placeholder="Notes" maxlength="255" value="<?= e((string)($row['notes'] ?? '')) ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-primary" title="Save status">
                                        <i class="bi bi-check-lg"></i>
                                    </button>
                                </form>
                                </div>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="card mt-4">
    <div class="card-header bg-transparent fw-semibold small"><i class="bi bi-list-check me-1"></i> Records — <?= e(date('d M Y', strtotime($date))) ?></div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Employee</th>
                    <th class="text-center">Clock In</th>
                    <th class="text-center">Clock Out</th>
                    <th class="text-end">Hours</th>
                    <th class="text-center">Status</th>
                    <th>Notes</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($records === []): ?>
                    <tr>
                        <td colspan="6" class="text-center text-muted py-4">No attendance records for this day.</td>
                    </tr>
                <?php endif; ?>
                <?php foreach ($records as $r): ?>
                    <?php [$slabel, $sclass] = $statusLabels[$r['status']] ?? [ucfirst($r['status']), 'bg-secondary']; ?>
                    <tr>
                        <td class="small"><?= e($r['employee_name']) ?><span class="text-muted"> · <?= e($r['employee_code']) ?></span></td>
                        <td class="text-center small"><?= $r['clock_in'] ? e(date('H:i', strtotime($r['clock_in']))) : '—' ?></td>
                        <td class="text-center small"><?= $r['clock_out'] ? e(date('H:i', strtotime($r['clock_out']))) : '—' ?></td>
                        <td class="text-end small"><?= $r['hours_worked'] !== null ? number_format((float) $r['hours_worked'], 2) . ' h' : '—' ?></td>
                        <td class="text-center"><span class="badge <?= $sclass ?>"><?= e($slabel) ?></span></td>
                        <td class="small text-muted"><?= e((string)($r['notes'] ?? '')) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php include VIEWS_PATH . '/partials/pagination.php'; ?>
</div>