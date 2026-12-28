<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../src/Support/View.php';
require_once __DIR__ . '/../../src/Support/Auth.php';
require_once __DIR__ . '/../../src/Models/StaffBookingRepository.php';

Auth::requireStaff(databaseConnection());

$repository = new StaffBookingRepository(databaseConnection());
$errors = [];
$search = trim((string) ($_GET['q'] ?? $_POST['q'] ?? ''));
$success = isset($_GET['checked_in']) && $_GET['checked_in'] === '1'
    ? 'Customer checked in and room assigned successfully.'
    : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::verifyCsrf($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please try again.';
    } else {
        $bookingId = filter_var($_POST['booking_id'] ?? null, FILTER_VALIDATE_INT);
        if ($bookingId === false || $bookingId === null || $bookingId < 1) {
            $errors[] = 'Select a valid booking to check in.';
        } else {
            try {
                $repository->checkInBooking((int) $bookingId, (int) $_SESSION['user']['id']);
                header('Location: check-in.php?q=' . rawurlencode($search) . '&checked_in=1');
                exit;
            } catch (DomainException | InvalidArgumentException $exception) {
                $errors[] = $exception->getMessage();
            } catch (Throwable) {
                $errors[] = 'Unable to check in this booking. Please try again.';
            }
        }
    }
}

$bookings = $repository->searchCheckInBookings($search);

ob_start();
?>
<section class="staff-page check-in-page">
    <div class="page-heading staff-heading">
        <div>
            <p class="eyebrow">Internal operations</p>
            <h1>Check-in and room assignment</h1>
            <p class="muted">Confirmed bookings scheduled for today, including walk-ins.</p>
        </div>
        <div class="staff-heading-actions">
            <a class="secondary-button" href="bookings.php">Booking management</a>
            <a class="button" href="walk-in.php">Create walk-in booking</a>
        </div>
    </div>

    <?php if ($success !== ''): ?>
        <div class="notice" role="status"><?= View::e($success) ?></div>
    <?php endif; ?>
    <?php if ($errors): ?>
        <div class="notice error" role="alert">
            <ul><?php foreach ($errors as $error): ?><li><?= View::e($error) ?></li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>

    <form class="check-in-search" method="get">
        <div class="field">
            <label for="q">Booking reference or customer name</label>
            <input id="q" name="q" value="<?= View::e($search) ?>" placeholder="Search today's confirmed bookings">
        </div>
        <button class="button" type="submit">Search</button>
    </form>

    <div class="booking-table-wrap">
        <table class="booking-table staff-booking-table check-in-table">
            <thead>
                <tr>
                    <th>Booking reference</th>
                    <th>Customer</th>
                    <th>Room</th>
                    <th>Schedule</th>
                    <th>Guests</th>
                    <th>Source</th>
                    <th>Status</th>
                    <th>Room assignment</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($bookings as $booking): ?>
                    <?php $start = new DateTimeImmutable($booking['start_at']); ?>
                    <?php $end = new DateTimeImmutable($booking['end_at']); ?>
                    <tr>
                        <td><strong><?= View::e($booking['reference']) ?></strong></td>
                        <td>
                            <strong><?= View::e($booking['customer_name']) ?></strong>
                            <?php if ($booking['customer_phone']): ?><br><span><?= View::e($booking['customer_phone']) ?></span><?php endif; ?>
                            <?php if ($booking['customer_email']): ?><br><span><?= View::e($booking['customer_email']) ?></span><?php endif; ?>
                        </td>
                        <td><?= View::e($booking['room_name']) ?> <span>(<?= View::e($booking['room_code']) ?>)</span></td>
                        <td><?= View::e($start->format('M j, Y g:i A')) ?> - <?= View::e($end->format('g:i A')) ?></td>
                        <td><?= (int) $booking['guest_count'] ?></td>
                        <td><?= View::e(str_replace('_', ' ', ucfirst($booking['source']))) ?></td>
                        <td><span class="booking-status status-<?= View::e($booking['status']) ?>"><?= View::e(str_replace('_', ' ', ucfirst($booking['status']))) ?></span></td>
                        <td>
                            <?php if ((int) $booking['is_check_in_window'] === 1): ?>
                                <form method="post">
                                    <input type="hidden" name="csrf_token" value="<?= View::e(Auth::csrfToken()) ?>">
                                    <input type="hidden" name="booking_id" value="<?= (int) $booking['id'] ?>">
                                    <input type="hidden" name="q" value="<?= View::e($search) ?>">
                                    <button class="button" type="submit">Check in and assign</button>
                                </form>
                            <?php else: ?>
                                <span class="muted">Outside check-in schedule</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$bookings): ?>
                    <tr><td colspan="8" class="table-empty">No confirmed bookings scheduled for today match this search.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <p class="result-note">Walk-in bookings appear here once they are confirmed in the existing staff booking workflow.</p>
</section>
<?php
View::layout('Check-in and room assignment', ob_get_clean());
