<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../src/Support/View.php';
require_once __DIR__ . '/../../src/Support/Auth.php';
require_once __DIR__ . '/../../src/Models/StaffBookingRepository.php';

Auth::requireStaff(databaseConnection());

$filters = [
    'reference' => trim((string) ($_GET['reference'] ?? '')),
    'customer' => trim((string) ($_GET['customer'] ?? '')),
    'date' => trim((string) ($_GET['date'] ?? '')),
    'source' => trim((string) ($_GET['source'] ?? '')),
    'status' => trim((string) ($_GET['status'] ?? '')),
];
$repository = new StaffBookingRepository(databaseConnection());
$stats = $repository->statistics();
$bookings = $repository->searchBookings($filters);

ob_start();
?>
<section class="staff-page">
    <div class="page-heading staff-heading">
        <div>
            <p class="eyebrow">Internal operations</p>
            <h1>Booking management</h1>
        </div>
        <div class="staff-heading-actions">
            <a class="secondary-button" href="history.php">Booking history</a>
            <a class="secondary-button" href="check-in.php">Check-in and room assignment</a>
            <a class="button" href="walk-in.php">Create walk-in booking</a>
        </div>
    </div>

    <div class="staff-stats">
        <div><span>Pending reservations</span><strong><?= $stats['pending'] ?></strong></div>
        <div><span>Confirmed bookings</span><strong><?= $stats['confirmed'] ?></strong></div>
        <div><span>Today's bookings</span><strong><?= $stats['today'] ?></strong></div>
        <div><span>Cancelled bookings</span><strong><?= $stats['cancelled'] ?></strong></div>
    </div>

    <form class="staff-filters" method="get">
        <div class="field">
            <label for="reference">Reference</label>
            <input id="reference" name="reference" value="<?= View::e($filters['reference']) ?>" placeholder="KTV-...">
        </div>
        <div class="field">
            <label for="customer">Customer</label>
            <input id="customer" name="customer" value="<?= View::e($filters['customer']) ?>" placeholder="Name, email, phone">
        </div>
        <div class="field">
            <label for="date">Booking date</label>
            <input id="date" name="date" type="date" value="<?= View::e($filters['date']) ?>">
        </div>
        <div class="field">
            <label for="source">Source</label>
            <select id="source" name="source">
                <option value="">All sources</option>
                <option value="online" <?= $filters['source'] === 'online' ? 'selected' : '' ?>>Online</option>
                <option value="walk_in" <?= $filters['source'] === 'walk_in' ? 'selected' : '' ?>>Walk-in</option>
            </select>
        </div>
        <div class="field">
            <label for="status">Status</label>
            <select id="status" name="status">
                <option value="">All statuses</option>
                <?php foreach (['pending', 'confirmed', 'checked_in', 'completed', 'rejected', 'cancelled', 'no_show'] as $status): ?>
                    <option value="<?= $status ?>" <?= $filters['status'] === $status ? 'selected' : '' ?>>
                        <?= View::e(ucwords(str_replace('_', ' ', $status))) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <button class="button" type="submit">Filter bookings</button>
    </form>

    <div class="booking-table-wrap">
        <table class="booking-table staff-booking-table">
            <thead>
                <tr>
                    <th>Reference</th>
                    <th>Customer</th>
                    <th>Room</th>
                    <th>Booking date</th>
                    <th>Start</th>
                    <th>End</th>
                    <th>Guests</th>
                    <th>Source</th>
                    <th>Status</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($bookings as $booking): ?>
                    <?php $start = new DateTimeImmutable($booking['start_at']); ?>
                    <?php $end = new DateTimeImmutable($booking['end_at']); ?>
                    <tr>
                        <td><strong><?= View::e($booking['reference']) ?></strong></td>
                        <td><?= View::e($booking['customer_name']) ?></td>
                        <td><?= View::e($booking['room_name']) ?> <span>(<?= View::e($booking['room_code']) ?>)</span></td>
                        <td><?= View::e($start->format('M j, Y')) ?></td>
                        <td><?= View::e($start->format('g:i A')) ?></td>
                        <td><?= View::e($end->format('g:i A')) ?></td>
                        <td><?= (int) $booking['guest_count'] ?></td>
                        <td><?= View::e(str_replace('_', ' ', ucfirst($booking['source']))) ?></td>
                        <td><span class="booking-status status-<?= View::e($booking['status']) ?>"><?= View::e(str_replace('_', ' ', ucfirst($booking['status']))) ?></span></td>
                        <td><a class="text-link" href="booking.php?id=<?= (int) $booking['id'] ?>">Details</a></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$bookings): ?>
                    <tr><td colspan="10" class="table-empty">No bookings match these filters.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <p class="result-note">Showing up to 300 matching bookings.</p>
</section>
<?php
View::layout('Booking management', ob_get_clean());
