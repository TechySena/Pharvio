<?php
/** Attendance report: per-employee summary over a period. */
$report   = $report ?? ['rows' => [], 'totals' => [], 'from' => '', 'to' => ''];
$employees = $employees ?? [];
$filters  = $filters ?? ['from' => '', 'to' => '', 'employee_id' => 0];
$totals   = $report['totals'] ?? [];
?>
<?php $tabsActive = 'attendance'; include __DIR__ . '/../employees/_tabs.php'; ?>

<div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-2">
    <div>
        <span class="badge text-bg-pharvio">Attendance report</span>
    </div>
    <a class="btn btn-sm btn-outline-secondary" href="<?= e(route_url('attendance')) ?>">
        <i class="bi bi-calendar-day me-1"></i>Day View
    </a>
</div>

<div class="card mb-3">
    <div class="card-body py-3">
        <form method="get" action="<?= e(route_url('attendance/report')) ?>" class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small fw-semibold">From</label>
                <input type="date" name="from" value="<?= e($filters['from']) ?>" class="form-control form-control-sm">
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-semibold">To</label>
                <input type="date" name="to" value="<?= e($filters['to']) ?>" class="form-control form-control-sm">
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-semibold">Employee</label>
                <select name="employee_id" class="form-select form-select-sm">
                    <option value="0">All employees</option>
                    <?php foreach ($employees as $emp): ?>
                        <option value="<?= (int) $emp['id'] ?>" <?= (int) $filters['employee_id'] === (int) $emp['id'] ? 'selected' : '' ?>>
                            <?= e($emp['name']) ?> (<?= e($emp['employee_code']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3 d-flex gap-2">
                <button type="submit" class="btn btn-sm btn-pharvio w-100">
                    <i class="bi bi-filter me-1"></i>Generate
                </button>
            </div>
        </form>
    </div>
</div>

<div class="row g-3 mb-4">
    <?php
    $cards = [
        ['Employees', (int) ($totals['employees'] ?? 0), 'bi-people'],
        ['Present days', (int) ($totals['present'] ?? 0), 'bi-check-circle'],
        ['Late', (int) ($totals['late'] ?? 0), 'bi-alarm'],
        ['Half days', (int) ($totals['half_day'] ?? 0), 'bi-sun'],
        ['Absent', (int) ($totals['absent'] ?? 0), 'bi-x-circle'],
        ['On leave', (int) ($totals['on_leave'] ?? 0), 'bi-calendar-x'],
        ['Hours worked', number_format((float) ($totals['hours'] ?? 0), 2), 'bi-clock-history'],
    ];
    foreach ($cards as $card): ?>
        <div class="col-6 col-md-3 col-xl-2">
            <div class="card card-kpi h-100">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <div class="kpi-label text-muted small"><?= e($card[0]) ?></div>
                            <div class="kpi-value fw-bold"><?= e($card[1]) ?></div>
                        </div>
                        <i class="bi <?= e($card[2]) ?> text-muted fs-5"></i>
                    </div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<div class="card">
    <div class="card-header bg-transparent fw-semibold small">
        <i class="bi bi-person-workspace me-1"></i> Summary — <?= e(date('d M Y', strtotime($report['from']))) ?> to <?= e(date('d M Y', strtotime($report['to']))) ?>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Employee</th>
                    <th class="text-center">Present</th>
                    <th class="text-center">Late</th>
                    <th class="text-center">Half Day</th>
                    <th class="text-center">Absent</th>
                    <th class="text-center">On Leave</th>
                    <th class="text-end">Hours</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($report['rows'] === []): ?>
                    <tr>
                        <td colspan="7" class="text-center text-muted py-4">No attendance in this period.</td>
                    </tr>
                <?php endif; ?>
                <?php foreach ($report['rows'] as $r): ?>
                    <tr>
                        <td>
                            <div class="fw-semibold"><?= e($r['name']) ?></div>
                            <div class="text-muted small"><?= e($r['employee_code']) ?> · <?= e($r['position']) ?></div>
                        </td>
                        <td class="text-center"><span class="badge bg-success"><?= (int) $r['present_days'] ?></span></td>
                        <td class="text-center"><span class="badge bg-warning text-dark"><?= (int) $r['late_days'] ?></span></td>
                        <td class="text-center"><span class="badge bg-info text-dark"><?= (int) $r['half_days'] ?></span></td>
                        <td class="text-center"><span class="badge bg-danger"><?= (int) $r['absent_days'] ?></span></td>
                        <td class="text-center"><span class="badge bg-secondary"><?= (int) $r['leave_days'] ?></span></td>
                        <td class="text-end fw-semibold"><?= number_format((float) $r['total_hours'], 2) ?> h</td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>