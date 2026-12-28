<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../src/Support/View.php';
require_once __DIR__ . '/../src/Support/Auth.php';
require_once __DIR__ . '/../src/Models/BookingRepository.php';

Auth::requireCustomer(databaseConnection());

$repository = new BookingRepository(databaseConnection());
$customerId = $repository->customerIdForUser((int) $_SESSION['user']['id']);
$bookings = $customerId === null ? [] : $repository->bookingsForCustomer($customerId);

ob_start();
?>
<section class="history-page">
    <div class="page-heading">
        <div>
            <p class="eyebrow">Customer account</p>
            <h1>My reservations</h1>
        </div>
        <div class="staff-heading-actions">
            <a class="secondary-button" href="history.php">Booking and transaction history</a>
            <a class="button" href="index.php">Browse rooms</a>
        </div>
    </div>

    <?php if (!$bookings): ?>
        <div class="empty-state">
            <p>You have no reservations yet.</p>
            <a class="text-link" href="index.php">Browse available rooms</a>
        </div>
    <?php else: ?>
        <div class="booking-table-wrap">
            <table class="booking-table">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Room</th>
                        <th>Date and time</th>
                        <th>Guests</th>
                        <th>Status</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($bookings as $booking): ?>
                        <?php $start = new DateTimeImmutable($booking['start_at']); ?>
                        <tr>
                            <td><strong><?= View::e($booking['reference']) ?></strong></td>
                            <td><?= View::e($booking['room_name']) ?><br><span><?= View::e($booking['category_name']) ?></span></td>
                            <td><?= View::e($start->format('M j, Y')) ?><br><span><?= View::e($start->format('g:i A')) ?></span></td>
                            <td><?= (int) $booking['guest_count'] ?></td>
                            <td><span class="booking-status status-<?= View::e($booking['status']) ?>"><?= View::e(str_replace('_', ' ', ucfirst($booking['status']))) ?></span></td>
                            <td><a class="text-link" href="reservation.php?id=<?= (int) $booking['id'] ?>">View</a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php
View::layout('My reservations', ob_get_clean());
