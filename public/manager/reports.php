<?php

declare(strict_types=1);

$managerPermission = 'manager.dashboard.view';
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../src/Models/ReportRepository.php';
require_once __DIR__ . '/../../src/Support/ReportCsv.php';

$roleId = (int) $_SESSION['user']['role_id'];
$canBookings = ManagerAccess::can($db, $roleId, 'manager.bookings.view');
$canBilling = ManagerAccess::can($db, $roleId, 'manager.billing.view');
$canSessions = ManagerAccess::can($db, $roleId, 'manager.sessions.view');
$canCustomers = ManagerAccess::can($db, $roleId, 'manager.customers.manage');

$availableReports = [];
if ($canBookings) {
    $availableReports += [
        'booking-summary' => 'Booking summary by status',
        'daily-bookings' => 'Daily bookings',
        'weekly-bookings' => 'Weekly bookings',
        'monthly-bookings' => 'Monthly bookings',
        'cancellations' => 'Cancellation report',
        'rejections' => 'Rejection report',
    ];
}
if ($canBilling) {
    $availableReports += [
        'daily-revenue' => 'Daily recorded revenue',
        'weekly-revenue' => 'Weekly recorded revenue',
        'monthly-revenue' => 'Monthly recorded revenue',
        'payment-methods' => 'Payment method summary',
    ];
}
if ($canSessions) {
    $availableReports += [
        'room-utilization' => 'Room utilization by sessions',
        'extensions' => 'Session extensions',
        'cleaning' => 'Cleaning activity',
        'maintenance' => 'Maintenance activity',
    ];
}
if ($canBookings && $canBilling) {
    $availableReports['category-performance'] = 'Room category performance';
}
if ($canBookings && $canCustomers) {
    $availableReports['customer-history'] = 'Customer booking history';
}

$errors = [];
$reportType = trim((string) ($_GET['report'] ?? ''));
if ($reportType === '' && $availableReports) {
    $reportType = (string) array_key_first($availableReports);
}
if ($reportType !== '' && !array_key_exists($reportType, $availableReports)) {
    http_response_code(403);
    $errors[] = 'Your current permissions do not allow this report.';
    $reportType = '';
}

$defaultFrom = new DateTimeImmutable('first day of this month');
$defaultTo = new DateTimeImmutable('today');
$parseDate = static function (string $value): ?DateTimeImmutable {
    if ($value === '') {
        return null;
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $issues = DateTimeImmutable::getLastErrors();
    if (
        !$date
        || ($issues !== false && ($issues['warning_count'] > 0 || $issues['error_count'] > 0))
        || $date->format('Y-m-d') !== $value
    ) {
        return null;
    }

    return $date;
};
$fromValue = trim((string) ($_GET['from'] ?? $defaultFrom->format('Y-m-d')));
$toValue = trim((string) ($_GET['to'] ?? $defaultTo->format('Y-m-d')));
$from = $parseDate($fromValue);
$to = $parseDate($toValue);
if ($from === null) {
    $errors[] = 'Enter a valid start date.';
    $from = $defaultFrom;
    $fromValue = $from->format('Y-m-d');
}
if ($to === null) {
    $errors[] = 'Enter a valid end date.';
    $to = $defaultTo;
    $toValue = $to->format('Y-m-d');
}
if ($from > $to) {
    $errors[] = 'The start date must be on or before the end date.';
    $from = $defaultFrom;
    $to = $defaultTo;
    $fromValue = $from->format('Y-m-d');
    $toValue = $to->format('Y-m-d');
}

$search = trim((string) ($_GET['q'] ?? ''));
$search = mb_substr($search, 0, 100);
$sort = trim((string) ($_GET['sort'] ?? ''));
$direction = strtoupper(trim((string) ($_GET['direction'] ?? 'DESC')));
$includeExtensionFees = $canBilling;
$reportData = null;
if ($reportType !== '') {
    $reportData = (new ReportRepository($db))->report(
        $reportType,
        $from,
        $to,
        $search,
        $sort,
        $direction,
        $includeExtensionFees
    );
}

if (($_GET['format'] ?? '') === 'csv' && $reportData !== null) {
    $fileName = 'voxroom-' . $reportType . '-' . $fromValue . '-to-' . $toValue . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fileName . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo (new ReportCsv())->render($reportData);
    exit;
}

$exportQuery = [
    'report' => $reportType,
    'from' => $fromValue,
    'to' => $toValue,
    'q' => $search,
    'sort' => $reportData['sort'] ?? $sort,
    'direction' => $reportData['direction'] ?? $direction,
    'format' => 'csv',
];
$csvUrl = 'reports.php?' . http_build_query($exportQuery);
$formatCell = static function (array $column, mixed $value): string {
    if ($value === null || $value === '') {
        return '—';
    }
    if ($column['type'] === 'currency') {
        return '₱' . number_format((float) $value, 2);
    }
    if ($column['type'] === 'decimal') {
        return number_format((float) $value, 2);
    }
    if ($column['type'] === 'number') {
        return number_format((float) $value, 0);
    }
    if ($column['type'] === 'status') {
        return str_replace('_', ' ', ucfirst((string) $value));
    }
    if (in_array($column['type'], ['date', 'datetime'], true)) {
        try {
            $date = new DateTimeImmutable((string) $value);
            return $date->format($column['type'] === 'date' ? 'M j, Y' : 'M j, Y g:i A');
        } catch (Throwable) {
            return (string) $value;
        }
    }

    return (string) $value;
};

ob_start();
?>
<div class="manager-page-heading">
    <div>
        <p class="eyebrow">Business intelligence</p>
        <h1>Booking &amp; business reports</h1>
        <p class="muted">Reports use recorded bookings, payments, sessions, and room-operation records.</p>
    </div>
</div>
<?php if ($errors): ?>
    <div class="manager-alert error" role="alert">
        <ul><?php foreach ($errors as $error): ?><li><?= View::e($error) ?></li><?php endforeach; ?></ul>
    </div>
<?php endif; ?>

<?php if (!$availableReports): ?>
    <section class="manager-panel">
        <p>Your current permissions do not include any report categories.</p>
    </section>
<?php elseif ($reportData !== null): ?>
    <form class="manager-filter report-filters" method="get">
        <div class="field">
            <label for="report">Report</label>
            <select id="report" name="report">
                <?php foreach ($availableReports as $key => $label): ?>
                    <option value="<?= View::e($key) ?>" <?= $reportType === $key ? 'selected' : '' ?>><?= View::e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field"><label for="from">From</label><input id="from" name="from" type="date" required value="<?= View::e($fromValue) ?>"></div>
        <div class="field"><label for="to">To</label><input id="to" name="to" type="date" required value="<?= View::e($toValue) ?>"></div>
        <div class="field"><label for="q">Search</label><input id="q" name="q" maxlength="100" value="<?= View::e($search) ?>" placeholder="Customer, room, reference"></div>
        <div class="field">
            <label for="sort">Sort by</label>
            <select id="sort" name="sort">
                <?php foreach ($reportData['sorts'] as $key => $label): ?>
                    <option value="<?= View::e($key) ?>" <?= $reportData['sort'] === $key ? 'selected' : '' ?>><?= View::e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="direction">Order</label>
            <select id="direction" name="direction">
                <option value="DESC" <?= $reportData['direction'] === 'DESC' ? 'selected' : '' ?>>Descending</option>
                <option value="ASC" <?= $reportData['direction'] === 'ASC' ? 'selected' : '' ?>>Ascending</option>
            </select>
        </div>
        <div class="report-filter-actions">
            <button class="button" type="submit">Run report</button>
            <a class="secondary-button" href="<?= View::e($csvUrl) ?>">Export CSV</a>
            <button class="secondary-button" type="button" onclick="window.print()">Print report</button>
        </div>
    </form>

    <section class="manager-panel report-output">
        <div class="page-heading staff-heading">
            <div>
                <h2><?= View::e($reportData['title']) ?></h2>
                <p class="muted">Period: <?= View::e($from->format('M j, Y')) ?> – <?= View::e($to->format('M j, Y')) ?> · <?= count($reportData['rows']) ?> rows</p>
            </div>
        </div>
        <div class="manager-table-wrap">
            <table class="manager-table report-table">
                <thead><tr><?php foreach ($reportData['columns'] as $column): ?><th><?= View::e($column['label']) ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                    <?php foreach ($reportData['rows'] as $row): ?>
                        <tr>
                            <?php foreach ($reportData['columns'] as $column): ?>
                                <td><?= View::e($formatCell($column, $row[$column['key']] ?? null)) ?></td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$reportData['rows']): ?>
                        <tr><td colspan="<?= count($reportData['columns']) ?>" class="table-empty">No records match these filters.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <p class="result-note">Reports are limited to 500 detail rows where applicable. CSV exports use the same filters and sort order.</p>
    </section>
<?php endif; ?>
<?php
$pageTitle = 'Business reports';
$body = ob_get_clean();
require __DIR__ . '/_render.php';
