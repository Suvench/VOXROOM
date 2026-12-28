<?php

declare(strict_types=1);

$managerPermission = 'manager.dashboard.view';
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../src/Models/DashboardRepository.php';

$errors = [];
$dateValue = trim((string) ($_GET['date'] ?? date('Y-m-d')));
$date = DateTimeImmutable::createFromFormat('!Y-m-d', $dateValue);
$dateIssues = DateTimeImmutable::getLastErrors();
if (
    !$date
    || ($dateIssues !== false && ($dateIssues['warning_count'] > 0 || $dateIssues['error_count'] > 0))
    || $date->format('Y-m-d') !== $dateValue
) {
    $errors[] = 'Enter a valid dashboard date.';
    $date = new DateTimeImmutable('today');
    $dateValue = $date->format('Y-m-d');
}

$monthValue = trim((string) ($_GET['month'] ?? date('Y-m')));
$month = DateTimeImmutable::createFromFormat('!Y-m', $monthValue);
$monthIssues = DateTimeImmutable::getLastErrors();
if (
    !$month
    || ($monthIssues !== false && ($monthIssues['warning_count'] > 0 || $monthIssues['error_count'] > 0))
    || $month->format('Y-m') !== $monthValue
) {
    $errors[] = 'Enter a valid month for the revenue summary.';
    $month = new DateTimeImmutable(date('Y-m-01'));
    $monthValue = $month->format('Y-m');
}
$monthStart = $month->modify('first day of this month')->setTime(0, 0, 0);
$nextMonthStart = $monthStart->modify('+1 month');
$selectedDayStart = $date->setTime(0, 0, 0);

$roleId = (int) $_SESSION['user']['role_id'];
$canBookings = ManagerAccess::can($db, $roleId, 'manager.bookings.view');
$canBilling = ManagerAccess::can($db, $roleId, 'manager.billing.view');
$canSessions = ManagerAccess::can($db, $roleId, 'manager.sessions.view');
$canStaff = ManagerAccess::can($db, $roleId, 'manager.staff.manage');
$canCustomers = ManagerAccess::can($db, $roleId, 'manager.customers.manage');

$dashboard = new DashboardRepository($db);
$bookingStats = $canBookings ? $dashboard->managerBookingStatistics() : null;
$bookingsForDate = $canBookings ? $dashboard->bookingsForDate($date) : null;
$dailyRevenue = $canBilling
    ? $dashboard->revenue($selectedDayStart, $selectedDayStart->modify('+1 day'))
    : null;
$monthlyRevenue = $canBilling
    ? $dashboard->revenue($monthStart, $nextMonthStart)
    : null;
$roomStats = $canSessions ? $dashboard->roomOperations() : null;
$activeSessions = $canSessions ? $dashboard->activeSessions() : [];
$cleaningRooms = $canSessions ? $dashboard->roomsNeedingCleaning() : [];
$maintenanceRooms = $canSessions ? $dashboard->roomsUnderMaintenance() : [];
$activeStaffCount = $canStaff ? $dashboard->activeStaffCount() : null;
$customerCount = $canCustomers ? $dashboard->customerCount() : null;
$pendingChangeRequests = $canBookings ? $dashboard->pendingChangeRequestCount() : null;
$utilization = $roomStats && (int) $roomStats['active_rooms'] > 0
    ? round((int) $roomStats['occupied_rooms'] / (int) $roomStats['active_rooms'] * 100, 1)
    : 0.0;

$flash = ManagerAccess::consumeFlash();
ob_start();
?>
<div class="manager-page-heading">
    <div>
        <p class="eyebrow">Business overview</p>
        <h1>Manager dashboard</h1>
        <p class="muted">Operational summaries from recorded bookings, room sessions, and payments.</p>
    </div>
</div>
<?php if ($flash): ?>
    <div class="manager-alert <?= View::e($flash['type']) ?>" role="status"><?= View::e($flash['message']) ?></div>
<?php endif; ?>
<?php if ($errors): ?>
    <div class="manager-alert error" role="alert">
        <ul><?php foreach ($errors as $error): ?><li><?= View::e($error) ?></li><?php endforeach; ?></ul>
    </div>
<?php endif; ?>

<form class="manager-filter dashboard-manager-filter" method="get">
    <div class="field">
        <label for="date">Booking &amp; revenue date</label>
        <input id="date" name="date" type="date" value="<?= View::e($dateValue) ?>">
    </div>
    <div class="field">
        <label for="month">Revenue month</label>
        <input id="month" name="month" type="month" value="<?= View::e($monthValue) ?>">
    </div>
    <button class="secondary-button" type="submit">Apply filters</button>
</form>

<?php if ($canBookings): ?>
    <section class="manager-panel">
        <h2>Bookings</h2>
        <div class="manager-stat-grid">
            <article class="manager-stat"><span>Total bookings</span><strong><?= $bookingStats['total'] ?></strong></article>
            <article class="manager-stat"><span>Bookings on <?= View::e($date->format('M j')) ?></span><strong><?= $bookingsForDate ?></strong></article>
            <article class="manager-stat"><span>Pending change requests</span><strong><?= $pendingChangeRequests ?></strong></article>
        </div>
        <h3>Booking status summary</h3>
        <div class="manager-stat-grid booking-status-summary">
            <?php foreach ($bookingStats['by_status'] as $status => $count): ?>
                <article class="manager-stat">
                    <span><?= View::e(ucwords(str_replace('_', ' ', $status))) ?></span>
                    <strong><?= $count ?></strong>
                </article>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>

<?php if ($canBilling): ?>
    <section class="manager-panel">
        <h2>Recorded payment revenue</h2>
        <p class="muted">Net revenue subtracts recorded refunds from deposits and payments.</p>
        <div class="manager-stat-grid">
            <article class="manager-stat">
                <span>Net on <?= View::e($date->format('M j, Y')) ?></span>
                <strong>₱<?= number_format((float) $dailyRevenue['net_revenue'], 2) ?></strong>
                <small>Collected ₱<?= number_format((float) $dailyRevenue['collected'], 2) ?> · Refunded ₱<?= number_format((float) $dailyRevenue['refunded'], 2) ?></small>
            </article>
            <article class="manager-stat">
                <span>Net for <?= View::e($month->format('F Y')) ?></span>
                <strong>₱<?= number_format((float) $monthlyRevenue['net_revenue'], 2) ?></strong>
                <small>Collected ₱<?= number_format((float) $monthlyRevenue['collected'], 2) ?> · Refunded ₱<?= number_format((float) $monthlyRevenue['refunded'], 2) ?></small>
            </article>
        </div>
    </section>
<?php endif; ?>

<?php if ($canSessions): ?>
    <section class="manager-panel">
        <h2>Room operations</h2>
        <div class="manager-stat-grid">
            <article class="manager-stat"><span>Active room sessions</span><strong><?= (int) $roomStats['active_sessions'] ?></strong></article>
            <article class="manager-stat"><span>Current room utilization</span><strong><?= number_format($utilization, 1) ?>%</strong><small><?= (int) $roomStats['occupied_rooms'] ?> occupied of <?= (int) $roomStats['active_rooms'] ?> active rooms</small></article>
            <article class="manager-stat"><span>Rooms needing cleaning</span><strong><?= (int) $roomStats['rooms_cleaning'] ?></strong></article>
            <article class="manager-stat"><span>Rooms under maintenance</span><strong><?= (int) $roomStats['rooms_maintenance'] ?></strong></article>
        </div>
        <div class="staff-dashboard-columns">
            <div>
                <h3>Active room sessions</h3>
                <ul class="dashboard-room-list">
                    <?php foreach ($activeSessions as $session): ?>
                        <li><strong><?= View::e($session['room_name']) ?> (<?= View::e($session['room_code']) ?>)</strong><span><?= View::e($session['customer_name']) ?> · <?= View::e($session['reference']) ?></span></li>
                    <?php endforeach; ?>
                    <?php if (!$activeSessions): ?><li class="muted">No active sessions.</li><?php endif; ?>
                </ul>
            </div>
            <div>
                <h3>Room conditions</h3>
                <ul class="dashboard-room-list">
                    <?php foreach ($cleaningRooms as $room): ?>
                        <li><strong><?= View::e($room['name']) ?></strong><span><?= View::e($room['code']) ?> · Needs cleaning</span></li>
                    <?php endforeach; ?>
                    <?php foreach ($maintenanceRooms as $room): ?>
                        <li><strong><?= View::e($room['name']) ?></strong><span><?= View::e($room['code']) ?> · <?= View::e($room['maintenance_issue'] ?: 'Under maintenance') ?></span></li>
                    <?php endforeach; ?>
                    <?php if (!$cleaningRooms && !$maintenanceRooms): ?><li class="muted">No rooms require attention.</li><?php endif; ?>
                </ul>
            </div>
        </div>
    </section>
<?php endif; ?>

<?php if ($canStaff || $canCustomers): ?>
    <section class="manager-panel">
        <h2>Account overview</h2>
        <div class="manager-stat-grid">
            <?php if ($canStaff): ?><article class="manager-stat"><span>Active staff accounts</span><strong><?= $activeStaffCount ?></strong></article><?php endif; ?>
            <?php if ($canCustomers): ?><article class="manager-stat"><span>Customer records</span><strong><?= $customerCount ?></strong></article><?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<?php if (!$canBookings && !$canBilling && !$canSessions && !$canStaff && !$canCustomers): ?>
    <section class="manager-panel">
        <p>Your dashboard access is active, but your current role permissions do not allow viewing operational, financial, or account summaries.</p>
    </section>
<?php endif; ?>
<?php
$pageTitle = 'Manager dashboard';
$body = ob_get_clean();
require __DIR__ . '/_render.php';
