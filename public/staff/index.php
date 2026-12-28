<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../src/Support/View.php';
require_once __DIR__ . '/../../src/Support/Auth.php';
require_once __DIR__ . '/../../src/Models/DashboardRepository.php';

Auth::requireStaff(databaseConnection());
$dateValue = trim((string) ($_GET['date'] ?? date('Y-m-d')));
$date = DateTimeImmutable::createFromFormat('!Y-m-d', $dateValue);
$dateIssues = DateTimeImmutable::getLastErrors();
$errors = [];
if (
    !$date
    || ($dateIssues !== false && ($dateIssues['warning_count'] > 0 || $dateIssues['error_count'] > 0))
    || $date->format('Y-m-d') !== $dateValue
) {
    $errors[] = 'Enter a valid booking date.';
    $date = new DateTimeImmutable('today');
    $dateValue = $date->format('Y-m-d');
}

$dashboard = (new DashboardRepository(databaseConnection()))->staffOverview($date);
$stats = $dashboard['stats'];

ob_start();
?>
<section class="staff-page staff-dashboard">
    <div class="page-heading staff-heading">
        <div>
            <p class="eyebrow">Internal operations</p>
            <h1>Staff dashboard</h1>
            <p class="muted">Live booking, session, cleaning, and maintenance overview.</p>
        </div>
        <div class="staff-heading-actions">
            <a class="button" href="bookings.php">Manage bookings</a>
            <a class="secondary-button" href="check-in.php">Check-in</a>
            <a class="secondary-button" href="room-conditions.php">Room care</a>
        </div>
    </div>

    <?php if ($errors): ?>
        <div class="notice error" role="alert">
            <ul><?php foreach ($errors as $error): ?><li><?= View::e($error) ?></li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>

    <form class="staff-filters dashboard-date-filter" method="get">
        <div class="field">
            <label for="date">Booking date</label>
            <input id="date" name="date" type="date" value="<?= View::e($dateValue) ?>">
        </div>
        <button class="secondary-button" type="submit">Apply date</button>
    </form>

    <div class="staff-stats">
        <div><span>Bookings on <?= View::e($date->format('M j')) ?></span><strong><?= $stats['date_bookings'] ?></strong></div>
        <div><span>Pending reservations</span><strong><?= $stats['pending_bookings'] ?></strong></div>
        <div><span>Active room sessions</span><strong><?= $stats['active_sessions'] ?></strong></div>
        <div><span>Rooms needing cleaning</span><strong><?= $stats['rooms_cleaning'] ?></strong></div>
        <div><span>Rooms under maintenance</span><strong><?= $stats['rooms_maintenance'] ?></strong></div>
    </div>

    <section class="manager-panel">
        <h2>Bookings for <?= View::e($date->format('F j, Y')) ?></h2>
        <div class="booking-table-wrap">
            <table class="booking-table staff-booking-table">
                <thead><tr><th>Reference</th><th>Customer</th><th>Room</th><th>Start</th><th>End</th><th>Source</th><th>Status</th></tr></thead>
                <tbody>
                    <?php foreach ($dashboard['bookings'] as $booking): ?>
                        <tr>
                            <td><a class="text-link" href="booking.php?id=<?= (int) $booking['id'] ?>"><?= View::e($booking['reference']) ?></a></td>
                            <td><?= View::e($booking['customer_name']) ?></td>
                            <td><?= View::e($booking['room_name']) ?> <span>(<?= View::e($booking['room_code']) ?>)</span></td>
                            <td><?= View::e((new DateTimeImmutable($booking['start_at']))->format('g:i A')) ?></td>
                            <td><?= View::e((new DateTimeImmutable($booking['end_at']))->format('g:i A')) ?></td>
                            <td><?= View::e(str_replace('_', ' ', ucfirst($booking['source']))) ?></td>
                            <td><span class="booking-status status-<?= View::e($booking['status']) ?>"><?= View::e(str_replace('_', ' ', ucfirst($booking['status']))) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$dashboard['bookings']): ?>
                        <tr><td colspan="7" class="table-empty">No bookings start on this date.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <p class="result-note">Showing up to 12 bookings. <a class="text-link" href="bookings.php?date=<?= View::e($dateValue) ?>">View booking management</a></p>
    </section>

    <section class="manager-panel">
        <div class="page-heading staff-heading">
            <div><h2>Active room sessions</h2></div>
            <a class="text-link" href="sessions.php">Manage sessions</a>
        </div>
        <div class="booking-table-wrap">
            <table class="booking-table staff-booking-table">
                <thead><tr><th>Room</th><th>Customer</th><th>Booking</th><th>Checked in</th><th>Scheduled end</th></tr></thead>
                <tbody>
                    <?php foreach ($dashboard['sessions'] as $session): ?>
                        <tr>
                            <td><?= View::e($session['room_name']) ?> <span>(<?= View::e($session['room_code']) ?>)</span></td>
                            <td><?= View::e($session['customer_name']) ?></td>
                            <td><?= View::e($session['reference']) ?></td>
                            <td><?= View::e((new DateTimeImmutable($session['checked_in_at']))->format('M j, g:i A')) ?></td>
                            <td><?= $session['scheduled_end'] ? View::e((new DateTimeImmutable($session['scheduled_end']))->format('M j, g:i A')) : 'Not scheduled' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$dashboard['sessions']): ?>
                        <tr><td colspan="5" class="table-empty">No active room sessions.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <div class="staff-dashboard-columns">
        <section class="manager-panel">
            <div class="page-heading staff-heading">
                <div><h2>Rooms needing cleaning</h2></div>
                <a class="text-link" href="room-conditions.php">Room care</a>
            </div>
            <ul class="dashboard-room-list">
                <?php foreach ($dashboard['cleaning_rooms'] as $room): ?>
                    <li>
                        <strong><?= View::e($room['name']) ?></strong>
                        <span><?= View::e($room['code']) ?> · <?= $room['cleaning_started_at'] ? 'Cleaning started ' . View::e((new DateTimeImmutable($room['cleaning_started_at']))->format('g:i A')) : 'Not started' ?></span>
                    </li>
                <?php endforeach; ?>
                <?php if (!$dashboard['cleaning_rooms']): ?><li class="muted">No rooms require cleaning.</li><?php endif; ?>
            </ul>
        </section>
        <section class="manager-panel">
            <div class="page-heading staff-heading">
                <div><h2>Rooms under maintenance</h2></div>
                <a class="text-link" href="room-conditions.php">Room care</a>
            </div>
            <ul class="dashboard-room-list">
                <?php foreach ($dashboard['maintenance_rooms'] as $room): ?>
                    <li>
                        <strong><?= View::e($room['name']) ?></strong>
                        <span><?= View::e($room['code']) ?><?= $room['maintenance_issue'] ? ' · ' . View::e($room['maintenance_issue']) : '' ?></span>
                    </li>
                <?php endforeach; ?>
                <?php if (!$dashboard['maintenance_rooms']): ?><li class="muted">No rooms are under maintenance.</li><?php endif; ?>
            </ul>
        </section>
    </div>
</section>
<?php
View::layout('Staff dashboard', ob_get_clean());
