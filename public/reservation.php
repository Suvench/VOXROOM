<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../src/Support/View.php';
require_once __DIR__ . '/../src/Support/Auth.php';
require_once __DIR__ . '/../src/Models/BookingRepository.php';
require_once __DIR__ . '/../src/Models/SessionExtensionRepository.php';

Auth::requireCustomer(databaseConnection());

$bookingId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$errors = [];
$success = isset($_GET['created']) && $_GET['created'] === '1';
$repository = new BookingRepository(databaseConnection());
$extensionRepository = new SessionExtensionRepository(databaseConnection(), $repository);
$maxDuration = $repository->maximumBookingDurationMinutes();
$customerId = $repository->customerIdForUser((int) $_SESSION['user']['id']);
$booking = null;
$changeRequests = [];
$activeSession = null;
$extensionHistory = [];
$extensionPending = false;

if ($customerId !== null && $bookingId !== false && $bookingId !== null) {
    $booking = $repository->findOwnedBooking((int) $bookingId, $customerId);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $booking) {
    if (!Auth::verifyCsrf($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please try again.';
    } else {
        $action = trim((string) ($_POST['action'] ?? ''));

        if ($action === 'extension') {
            $minutes = filter_var($_POST['minutes'] ?? null, FILTER_VALIDATE_INT);
            if ($booking['status'] !== 'checked_in' || $customerId === null) {
                $errors[] = 'An active checked-in booking is required to request an extension.';
            } elseif ($minutes === false || $minutes < 1) {
                $errors[] = 'Enter a valid extension duration in minutes.';
            } else {
                try {
                    $extensionRepository->requestExtension(
                        (int) $booking['id'],
                        $customerId,
                        (int) $minutes
                    );
                    $success = true;
                } catch (DomainException | InvalidArgumentException $exception) {
                    $errors[] = $exception->getMessage();
                } catch (Throwable) {
                    $errors[] = 'Unable to submit the extension request. Please try again.';
                }
            }
        } elseif (!in_array($booking['status'], ['pending', 'confirmed', 'checked_in'], true)) {
            $errors[] = 'A change request cannot be submitted for this reservation status.';
        } elseif ($action === 'cancel') {
            $cutoff = max(0, (int) $repository->policyValue('cancellation_cutoff_minutes', '0'));
            $cancelDeadline = (new DateTimeImmutable($booking['start_at']))->modify("-{$cutoff} minutes");
            if ($cutoff > 0 && new DateTimeImmutable() > $cancelDeadline) {
                $errors[] = 'The cancellation cutoff has passed.';
            } elseif ($repository->hasPendingChangeRequest((int) $booking['id'], 'Cancellation')) {
                $errors[] = 'A cancellation request is already pending.';
            } else {
                $reason = trim((string) ($_POST['reason'] ?? ''));
                if ($reason === '') {
                    $errors[] = 'Please provide a cancellation reason.';
                } else {
                    $repository->createChangeRequest(
                        (int) $booking['id'],
                        'Cancellation request: ' . substr($reason, 0, 900)
                    );
                    $success = true;
                }
            }
        } elseif ($action === 'reschedule') {
            $date = trim((string) ($_POST['date'] ?? ''));
            $startTime = trim((string) ($_POST['start'] ?? ''));
            $duration = filter_var($_POST['duration'] ?? null, FILTER_VALIDATE_INT);

            if ($date === '' || $startTime === '') {
                $errors[] = 'New date and start time are required.';
            } elseif ($duration === false || $duration < 60 || $duration > $maxDuration) {
                $errors[] = 'New duration must be at least 1 hour and no more than ' . $maxDuration . ' minutes.';
            } else {
                try {
                    $newStart = new DateTimeImmutable($date . ' ' . $startTime);
                    $newEnd = $newStart->modify('+' . $duration . ' minutes');
                    $cutoff = max(0, (int) $repository->policyValue('reschedule_cutoff_minutes', '0'));
                    $rescheduleDeadline = (new DateTimeImmutable($booking['start_at']))->modify("-{$cutoff} minutes");

                    if ($cutoff > 0 && new DateTimeImmutable() > $rescheduleDeadline) {
                        $errors[] = 'The rescheduling cutoff has passed.';
                    } elseif ($newStart <= new DateTimeImmutable()) {
                        $errors[] = 'Rescheduled start time must be in the future.';
                    } elseif (!$repository->isWithinOperatingHours($newStart, $newEnd)) {
                        $errors[] = 'The proposed reschedule is outside operating hours.';
                    } elseif (($conflict = $repository->availabilityConflict(
                        (int) $booking['room_id'],
                        $newStart,
                        $newEnd,
                        (int) $booking['id']
                    )) !== null) {
                        $errors[] = $conflict;
                    } elseif ($repository->hasPendingChangeRequest((int) $booking['id'], 'Reschedule')) {
                        $errors[] = 'A reschedule request is already pending.';
                    } else {
                        $repository->createChangeRequest(
                            (int) $booking['id'],
                            'Reschedule request: ' . $newStart->format('Y-m-d H:i') . ' to ' . $newEnd->format('Y-m-d H:i')
                        );
                        $success = true;
                    }
                } catch (Exception) {
                    $errors[] = 'Enter a valid reschedule date and time.';
                }
            }
        } else {
            $errors[] = 'Select a valid change request.';
        }
    }
}

if ($booking && $customerId !== null) {
    $requestQuery = databaseConnection()->prepare("
        SELECT details,status,created_at
        FROM booking_change_requests
        WHERE booking_id=:booking_id
        ORDER BY created_at DESC,id DESC
    ");
    $requestQuery->execute(['booking_id' => (int) $booking['id']]);
    $changeRequests = $requestQuery->fetchAll();
    $activeSession = $extensionRepository->activeSessionForOwnedBooking(
        (int) $booking['id'],
        $customerId
    );
    $extensionHistory = $extensionRepository->historyForOwnedBooking(
        (int) $booking['id'],
        $customerId
    );
    $extensionPending = $extensionRepository->hasPendingRequestForOwnedBooking(
        (int) $booking['id'],
        $customerId
    );
}

ob_start();
?>
<a class="back-link" href="reservations.php">&larr; My reservations</a>

<?php if (!$booking): ?>
    <div class="empty-state">
        <h1>Reservation not found</h1>
        <p>You do not have permission to view this reservation.</p>
        <a class="button" href="reservations.php">Back to reservations</a>
    </div>
<?php else: ?>
    <?php $start = new DateTimeImmutable($booking['start_at']); ?>
    <?php $end = new DateTimeImmutable($booking['end_at']); ?>

    <section class="reservation-detail">
        <div>
            <p class="eyebrow">Reservation details</p>
            <h1><?= View::e($booking['reference']) ?></h1>

            <?php if ($success): ?>
                <div class="notice" role="status">
                    <?= isset($_GET['created']) ? 'Reservation submitted successfully.' : 'Your change request was submitted.' ?>
                </div>
            <?php endif; ?>

            <?php if ($errors): ?>
                <div class="notice error" role="alert">
                    <ul>
                        <?php foreach ($errors as $error): ?>
                            <li><?= View::e($error) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <dl class="reservation-summary-list">
                <dt>Room</dt>
                <dd><?= View::e($booking['room_name']) ?> (<?= View::e($booking['room_code']) ?>)</dd>
                <dt>Category</dt>
                <dd><?= View::e($booking['category_name']) ?></dd>
                <dt>Package</dt>
                <dd><?= View::e($booking['package_name'] ?: 'Hourly booking') ?></dd>
                <dt>Date</dt>
                <dd><?= View::e($start->format('M j, Y')) ?></dd>
                <dt>Time</dt>
                <dd><?= View::e($start->format('g:i A')) ?>–<?= View::e($end->format('g:i A')) ?></dd>
                <dt>Guests</dt>
                <dd><?= (int) $booking['guest_count'] ?> / <?= (int) $booking['capacity'] ?></dd>
                <dt>Estimated rate</dt>
                <dd>₱<?= number_format((float) $booking['quoted_rate'], 2) ?></dd>
                <dt>Required deposit</dt>
                <dd>₱<?= number_format((float) $booking['deposit_required'], 2) ?></dd>
                <dt>Status</dt>
                <dd><span class="booking-status status-<?= View::e($booking['status']) ?>"><?= View::e(str_replace('_', ' ', ucfirst($booking['status']))) ?></span></dd>
            </dl>
        </div>

        <?php if (in_array($booking['status'], ['pending', 'confirmed', 'checked_in'], true)): ?>
            <aside class="change-panel">
                <h2>Request a change</h2>

                <form class="change-form" method="post">
                    <input type="hidden" name="csrf_token" value="<?= View::e(Auth::csrfToken()) ?>">
                    <input type="hidden" name="action" value="cancel">
                    <label for="reason">Cancellation reason</label>
                    <textarea id="reason" name="reason" rows="3" maxlength="900" required></textarea>
                    <button class="secondary-button" type="submit">Request cancellation</button>
                </form>

                <form class="change-form" method="post">
                    <input type="hidden" name="csrf_token" value="<?= View::e(Auth::csrfToken()) ?>">
                    <input type="hidden" name="action" value="reschedule">
                    <div class="field">
                        <label for="reschedule-date">New date</label>
                        <input id="reschedule-date" name="date" type="date" required>
                    </div>
                    <div class="field">
                        <label for="reschedule-start">New start time</label>
                        <input id="reschedule-start" name="start" type="time" required>
                    </div>
                    <div class="field">
                        <label for="reschedule-duration">Duration</label>
                        <select id="reschedule-duration" name="duration">
                            <?php foreach (array_values(array_unique(array_merge(range(60, max(60, intdiv($maxDuration, 60) * 60), 60), [$maxDuration]))) as $duration): ?>
                                <option value="<?= $duration ?>"><?= $duration / 60 ?> <?= $duration === 60 ? 'hour' : 'hours' ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button class="secondary-button" type="submit">Request reschedule</button>
                </form>

                <?php if ($activeSession && $activeSession['scheduled_end'] !== null): ?>
                    <form class="change-form extension-form" method="post">
                        <h3>Request a session extension</h3>
                        <p>Current scheduled end: <strong><?= View::e((new DateTimeImmutable($activeSession['scheduled_end']))->format('M j, Y g:i A')) ?></strong></p>
                        <p>Extension rate: ₱<?= number_format((float) $activeSession['extension_rate'], 2) ?> per hour. Charges are prorated to the requested minutes and confirmed by staff.</p>
                        <?php if ($extensionPending): ?>
                            <p class="notice" role="status">An extension request is already pending for this session.</p>
                        <?php else: ?>
                            <?php
                            $scheduledDuration = (new DateTimeImmutable($activeSession['scheduled_end']))->getTimestamp()
                                - (new DateTimeImmutable($booking['start_at']))->getTimestamp();
                            $extensionMinutesAvailable = max(
                                0,
                                $maxDuration - (int) ceil($scheduledDuration / 60)
                            );
                            ?>
                            <?php if ($extensionMinutesAvailable > 0): ?>
                                <input type="hidden" name="csrf_token" value="<?= View::e(Auth::csrfToken()) ?>">
                                <input type="hidden" name="action" value="extension">
                                <div class="field">
                                    <label for="extension-minutes">Additional minutes</label>
                                    <input id="extension-minutes" name="minutes" type="number" min="1" max="<?= $extensionMinutesAvailable ?>" required>
                                </div>
                                <button class="secondary-button" type="submit">Request extension</button>
                                <p class="muted">Up to <?= $extensionMinutesAvailable ?> additional minutes are allowed by the maximum booking duration setting. Operating hours and room availability also apply.</p>
                            <?php else: ?>
                                <p class="muted">The maximum booking duration has been reached.</p>
                            <?php endif; ?>
                        <?php endif; ?>
                    </form>
                <?php elseif ($activeSession): ?>
                    <p class="muted">An extension cannot be requested because this session has no scheduled end time.</p>
                <?php endif; ?>
            </aside>
        <?php endif; ?>
    </section>
    <?php if ($changeRequests): ?>
        <section class="manager-panel">
            <h2>Change request history</h2>
            <?php foreach ($changeRequests as $request): ?>
                <p><strong><?= View::e(ucfirst($request['status'])) ?></strong> · <?= View::e($request['details']) ?> · <?= View::e($request['created_at']) ?></p>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>
    <?php if ($extensionHistory): ?>
        <section class="manager-panel">
            <h2>Approved session extension history</h2>
            <div class="booking-table-wrap">
                <table class="booking-table">
                    <thead><tr><th>Approved at</th><th>Additional time</th><th>Additional charge</th><th>Approved by</th></tr></thead>
                    <tbody>
                        <?php foreach ($extensionHistory as $extension): ?>
                            <tr>
                                <td><?= View::e((new DateTimeImmutable($extension['created_at']))->format('M j, Y g:i A')) ?></td>
                                <td><?= (int) $extension['minutes'] ?> minutes</td>
                                <td>₱<?= number_format((float) $extension['fee'], 2) ?></td>
                                <td><?= View::e($extension['approved_by_name'] ?: 'Staff') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>
<?php endif;

View::layout('Reservation', ob_get_clean());
