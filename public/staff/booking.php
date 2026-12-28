<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../src/Support/View.php';
require_once __DIR__ . '/../../src/Support/Auth.php';
require_once __DIR__ . '/../../src/Models/StaffBookingRepository.php';

Auth::requireStaff(databaseConnection());

$bookingId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$bookingId = $bookingId !== false && $bookingId !== null ? (int) $bookingId : 0;
$repository = new StaffBookingRepository(databaseConnection());
$errors = [];
$success = isset($_GET['created']) && $_GET['created'] === 'walk_in'
    ? 'Walk-in booking created successfully.'
    : '';
$booking = $bookingId > 0 ? $repository->findBooking($bookingId) : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $booking) {
    if (!Auth::verifyCsrf($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please try again.';
    } else {
        $action = trim((string) ($_POST['action'] ?? ''));
        $staffId = (int) $_SESSION['user']['id'];

        try {
            if ($action === 'confirm') {
                $repository->updateBookingStatus($bookingId, 'confirmed', 'Online reservation confirmed by staff', $staffId);
                $success = 'Reservation confirmed.';
            } elseif ($action === 'reject') {
                $reason = trim((string) ($_POST['reason'] ?? ''));
                if ($reason === '') {
                    throw new DomainException('A reason is required to reject a reservation.');
                }
                $repository->updateBookingStatus(
                    $bookingId,
                    'rejected',
                    'Online reservation rejected: ' . substr($reason, 0, 210),
                    $staffId
                );
                $success = 'Reservation rejected.';
            } elseif ($action === 'change_request') {
                $requestId = filter_var($_POST['request_id'] ?? null, FILTER_VALIDATE_INT);
                $decision = trim((string) ($_POST['decision'] ?? ''));
                $note = trim((string) ($_POST['staff_note'] ?? ''));
                if ($requestId === false || $requestId === null) {
                    throw new DomainException('Select a valid customer request.');
                }
                $repository->updateChangeRequest($requestId, $bookingId, $decision, $note, $staffId);
                $success = 'Customer change request ' . $decision . '.';
            } else {
                throw new DomainException('Select a valid booking action.');
            }
        } catch (DomainException | InvalidArgumentException $exception) {
            $errors[] = $exception->getMessage();
        } catch (Throwable) {
            $errors[] = 'Unable to process the booking action. Please try again.';
        }

        $booking = $repository->findBooking($bookingId);
    }
}

ob_start();
?>
<a class="back-link" href="bookings.php">&larr; Booking management</a>

<?php if (!$booking): ?>
    <div class="empty-state">
        <h1>Booking not found</h1>
        <a class="button" href="bookings.php">Back to bookings</a>
    </div>
<?php else: ?>
    <?php $start = new DateTimeImmutable($booking['start_at']); ?>
    <?php $end = new DateTimeImmutable($booking['end_at']); ?>
    <section class="staff-detail-page">
        <div class="page-heading">
            <div>
                <p class="eyebrow">Booking details</p>
                <h1><?= View::e($booking['reference']) ?></h1>
            </div>
            <span class="booking-status status-<?= View::e($booking['status']) ?>"><?= View::e(str_replace('_', ' ', ucfirst($booking['status']))) ?></span>
        </div>

        <?php if ($success !== ''): ?>
            <div class="notice" role="status"><?= View::e($success) ?></div>
        <?php endif; ?>
        <?php if ($errors): ?>
            <div class="notice error" role="alert">
                <ul><?php foreach ($errors as $error): ?><li><?= View::e($error) ?></li><?php endforeach; ?></ul>
            </div>
        <?php endif; ?>

        <div class="staff-detail-grid">
            <div>
                <dl class="reservation-summary-list">
                    <dt>Customer</dt><dd><?= View::e($booking['customer_name']) ?></dd>
                    <dt>Email</dt><dd><?= View::e($booking['customer_email'] ?: '—') ?></dd>
                    <dt>Phone</dt><dd><?= View::e($booking['customer_phone'] ?: '—') ?></dd>
                    <dt>Room</dt><dd><?= View::e($booking['room_name']) ?> (<?= View::e($booking['room_code']) ?>)</dd>
                    <dt>Category</dt><dd><?= View::e($booking['category_name']) ?></dd>
                    <dt>Package</dt><dd><?= View::e($booking['package_name'] ?: 'Hourly booking') ?></dd>
                    <dt>Date</dt><dd><?= View::e($start->format('M j, Y')) ?></dd>
                    <dt>Time</dt><dd><?= View::e($start->format('g:i A')) ?>–<?= View::e($end->format('g:i A')) ?></dd>
                    <dt>Guests</dt><dd><?= (int) $booking['guest_count'] ?> / <?= (int) $booking['room_capacity'] ?></dd>
                    <dt>Source</dt><dd><?= View::e(str_replace('_', ' ', ucfirst($booking['source']))) ?></dd>
                    <dt>Quoted rate</dt><dd>₱<?= number_format((float) $booking['quoted_rate'], 2) ?></dd>
                    <dt>Created</dt><dd><?= View::e((new DateTimeImmutable($booking['created_at']))->format('M j, Y g:i A')) ?></dd>
                </dl>

                <?php if ($booking['status'] === 'pending'): ?>
                    <div class="staff-actions">
                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?= View::e(Auth::csrfToken()) ?>">
                            <input type="hidden" name="action" value="confirm">
                            <button class="button" type="submit">Confirm reservation</button>
                        </form>
                        <form method="post" class="reject-form">
                            <input type="hidden" name="csrf_token" value="<?= View::e(Auth::csrfToken()) ?>">
                            <input type="hidden" name="action" value="reject">
                            <label for="reason">Rejection reason</label>
                            <textarea id="reason" name="reason" rows="2" maxlength="210" required></textarea>
                            <button class="secondary-button" type="submit">Reject reservation</button>
                        </form>
                    </div>
                <?php endif; ?>
            </div>

            <aside class="staff-history">
                <h2>Customer change requests</h2>
                <?php if (!$booking['requests']): ?>
                    <p class="muted">No change requests.</p>
                <?php else: ?>
                    <?php foreach ($booking['requests'] as $request): ?>
                        <article class="request-item">
                            <p><?= View::e($request['details']) ?></p>
                            <p class="request-meta">
                                <?= View::e(ucfirst($request['status'])) ?> ·
                                <?= View::e((new DateTimeImmutable($request['created_at']))->format('M j, Y g:i A')) ?>
                            </p>
                            <?php if ($request['status'] === 'pending'): ?>
                                <?php if (str_starts_with($request['details'], 'Extension request:')): ?>
                                    <p class="request-meta">Review this request in <a class="text-link" href="extensions.php">session extensions</a>.</p>
                                <?php else: ?>
                                    <form class="request-actions" method="post">
                                        <input type="hidden" name="csrf_token" value="<?= View::e(Auth::csrfToken()) ?>">
                                        <input type="hidden" name="action" value="change_request">
                                        <input type="hidden" name="request_id" value="<?= (int) $request['id'] ?>">
                                        <input type="text" name="staff_note" maxlength="240" placeholder="Optional handling note">
                                        <button class="button" type="submit" name="decision" value="approved">Approve</button>
                                        <button class="secondary-button" type="submit" name="decision" value="rejected">Reject</button>
                                    </form>
                                <?php endif; ?>
                            <?php elseif ($request['handled_by_name']): ?>
                                <p class="request-meta">Handled by <?= View::e($request['handled_by_name']) ?></p>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                <?php endif; ?>

                <h2>Booking history</h2>
                <?php if (!$booking['history']): ?>
                    <p class="muted">No status history.</p>
                <?php else: ?>
                    <ul class="history-list">
                        <?php foreach ($booking['history'] as $item): ?>
                            <li>
                                <strong><?= View::e(str_replace('_', ' ', ucfirst($item['status']))) ?></strong>
                                <span><?= View::e((new DateTimeImmutable($item['created_at']))->format('M j, Y g:i A')) ?></span>
                                <?php if ($item['reason']): ?><p><?= View::e($item['reason']) ?></p><?php endif; ?>
                                <?php if ($item['changed_by_name']): ?><small>By <?= View::e($item['changed_by_name']) ?></small><?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </aside>
        </div>
    </section>
<?php endif; ?>
<?php
View::layout('Booking details', ob_get_clean());
