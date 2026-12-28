<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../src/Support/View.php';
require_once __DIR__ . '/../src/Support/Auth.php';
require_once __DIR__ . '/../src/Models/DashboardRepository.php';

Auth::requireCustomer(databaseConnection());
$errors = [];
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

$fromValue = trim((string) ($_GET['from'] ?? ''));
$toValue = trim((string) ($_GET['to'] ?? ''));
$from = $parseDate($fromValue);
$to = $parseDate($toValue);
if ($fromValue !== '' && $from === null) {
    $errors[] = 'Enter a valid start date for booking history.';
}
if ($toValue !== '' && $to === null) {
    $errors[] = 'Enter a valid end date for booking history.';
}
if ($from !== null && $to !== null && $from > $to) {
    $errors[] = 'The history start date must be on or before its end date.';
    $from = null;
    $to = null;
}

$dashboard = (new DashboardRepository(databaseConnection()))->customerReservations(
    (int) $_SESSION['user']['id'],
    $from,
    $to
);
$customer = $dashboard['customer'];

ob_start();
?>
<section class="account-page customer-dashboard">
    <p class="eyebrow">Customer dashboard</p>
    <h1>Hello, <?= View::e($customer['full_name']) ?></h1>
    <div class="account-summary">
        <dl>
            <dt>Name</dt>
            <dd><?= View::e($customer['full_name']) ?></dd>
            <dt>Email</dt>
            <dd><?= View::e($customer['email']) ?></dd>
            <dt>Account type</dt>
            <dd>Customer</dd>
        </dl>
    </div>

    <div class="staff-heading-actions customer-dashboard-actions">
        <a class="button" href="index.php">Browse rooms</a>
        <a class="secondary-button" href="reservations.php">Manage reservations</a>
        <a class="secondary-button" href="history.php">Booking and transaction history</a>
    </div>

    <?php if ($errors): ?>
        <div class="notice error" role="alert">
            <ul><?php foreach ($errors as $error): ?><li><?= View::e($error) ?></li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>

    <section class="manager-panel">
        <h2>Upcoming reservations</h2>
        <div class="booking-table-wrap">
            <table class="booking-table">
                <thead><tr><th>Reference</th><th>Room</th><th>Schedule</th><th>Guests</th><th>Status</th></tr></thead>
                <tbody>
                    <?php foreach ($dashboard['upcoming'] as $booking): ?>
                        <tr>
                            <td><strong><?= View::e($booking['reference']) ?></strong></td>
                            <td><?= View::e($booking['room_name']) ?> <span>(<?= View::e($booking['room_code']) ?>)</span></td>
                            <td><?= View::e((new DateTimeImmutable($booking['start_at']))->format('M j, Y g:i A')) ?><br><span>to <?= View::e((new DateTimeImmutable($booking['end_at']))->format('g:i A')) ?></span></td>
                            <td><?= (int) $booking['guest_count'] ?></td>
                            <td><span class="booking-status status-<?= View::e($booking['status']) ?>"><?= View::e(str_replace('_', ' ', ucfirst($booking['status']))) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$dashboard['upcoming']): ?>
                        <tr><td colspan="5" class="table-empty">No upcoming reservations.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="manager-panel">
        <div class="page-heading staff-heading">
            <div><h2>Booking history &amp; current statuses</h2></div>
        </div>
        <form class="staff-filters customer-history-filter" method="get">
            <div class="field"><label for="from">From</label><input id="from" name="from" type="date" value="<?= View::e($fromValue) ?>"></div>
            <div class="field"><label for="to">To</label><input id="to" name="to" type="date" value="<?= View::e($toValue) ?>"></div>
            <button class="secondary-button" type="submit">Filter history</button>
            <a class="text-link" href="account.php">Clear filter</a>
        </form>
        <div class="booking-table-wrap">
            <table class="booking-table">
                <thead><tr><th>Reference</th><th>Room</th><th>Booking date</th><th>Guests</th><th>Status</th></tr></thead>
                <tbody>
                    <?php foreach ($dashboard['history'] as $booking): ?>
                        <tr>
                            <td><strong><?= View::e($booking['reference']) ?></strong></td>
                            <td><?= View::e($booking['room_name']) ?> <span>(<?= View::e($booking['room_code']) ?>)</span></td>
                            <td><?= View::e((new DateTimeImmutable($booking['start_at']))->format('M j, Y g:i A')) ?></td>
                            <td><?= (int) $booking['guest_count'] ?></td>
                            <td><span class="booking-status status-<?= View::e($booking['status']) ?>"><?= View::e(str_replace('_', ' ', ucfirst($booking['status']))) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$dashboard['history']): ?>
                        <tr><td colspan="5" class="table-empty">No reservations match this date range.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <p class="result-note">Showing up to 50 reservations.</p>
    </section>
</section>
<?php
View::layout('Customer dashboard', ob_get_clean());
