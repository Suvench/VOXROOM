<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../src/Support/View.php';
require_once __DIR__ . '/../src/Support/Auth.php';
require_once __DIR__ . '/../src/Models/BookingRepository.php';

Auth::requireCustomer(databaseConnection());

$roomId = filter_input(INPUT_GET, 'room_id', FILTER_VALIDATE_INT);
$roomId = $roomId !== false && $roomId !== null ? (int) $roomId : 0;
$repository = new BookingRepository(databaseConnection());
$room = $roomId > 0 ? $repository->findRoom($roomId) : null;
$maxDuration = $repository->maximumBookingDurationMinutes();
$requiredDeposit = (float) $repository->policyValue('default_deposit_amount', '0.00');

$errors = [];
$values = [
    'date' => isset($_GET['date']) ? trim((string) $_GET['date']) : '',
    'start' => isset($_GET['start']) ? trim((string) $_GET['start']) : '',
    'duration' => '60',
    'package_id' => '',
    'guest_count' => '1',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $values['date'] = trim((string) ($_POST['date'] ?? ''));
    $values['start'] = trim((string) ($_POST['start'] ?? ''));
    $values['duration'] = trim((string) ($_POST['duration'] ?? ''));
    $values['package_id'] = trim((string) ($_POST['package_id'] ?? ''));
    $values['guest_count'] = trim((string) ($_POST['guest_count'] ?? ''));

    if (!Auth::verifyCsrf($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please try again.';
    }
    if (!$room) {
        $errors[] = 'Select a valid active room.';
    }

    $start = null;
    $end = null;
    $package = null;
    $durationMinutes = filter_var($values['duration'], FILTER_VALIDATE_INT);
    $guestCount = filter_var($values['guest_count'], FILTER_VALIDATE_INT);

    if ($durationMinutes === false || $durationMinutes < 60 || $durationMinutes > $maxDuration) {
        $errors[] = 'Duration must be at least 1 hour and no more than ' . $maxDuration . ' minutes.';
    }

    if ($guestCount === false || $guestCount < 1) {
        $errors[] = 'Guest count must be at least 1.';
    } elseif ($room && $guestCount > (int) $room['capacity']) {
        $errors[] = 'Guest count exceeds this room\'s capacity.';
    }

    if ($values['package_id'] !== '') {
        $packageId = filter_var($values['package_id'], FILTER_VALIDATE_INT);
        if ($packageId === false || $room === null) {
            $errors[] = 'Select a valid package.';
        } else {
            $package = $repository->findPackage($packageId, (int) $room['category_id']);
            if (!$package) {
                $errors[] = 'Select a valid package for this room.';
            } else {
                $durationMinutes = (int) $package['duration_minutes'];
                $values['duration'] = (string) $durationMinutes;
                if ($durationMinutes > $maxDuration) {
                    $errors[] = 'The selected package exceeds the configured maximum booking duration.';
                }
            }
        }
    }

    if ($values['date'] === '' || $values['start'] === '') {
        $errors[] = 'Booking date and start time are required.';
    } else {
        try {
            $start = new DateTimeImmutable($values['date'] . ' ' . $values['start']);
            $end = $start->modify('+' . (int) $durationMinutes . ' minutes');

            if ($start <= new DateTimeImmutable()) {
                $errors[] = 'Reservation start time must be in the future.';
            }
            if (!$repository->isWithinOperatingHours($start, $end)) {
                $errors[] = 'The booking is outside operating hours.';
            }
        } catch (Exception) {
            $errors[] = 'Enter a valid booking date and start time.';
        }
    }

    if ($errors === [] && $room && $start && $end) {
        $conflict = $repository->availabilityConflict((int) $room['id'], $start, $end);
        if ($conflict !== null) {
            $errors[] = $conflict;
        }
    }

    if ($errors === []) {
        $customerId = $repository->customerIdForUser((int) $_SESSION['user']['id']);
        if ($customerId === null) {
            $errors[] = 'A customer profile was not found for this account.';
        } else {
            $quotedRate = $package
                ? (float) $package['price']
                : (float) $room['hourly_rate'] * ((int) $durationMinutes / 60);

            try {
                $created = $repository->createBooking(
                    $customerId,
                    (int) $_SESSION['user']['id'],
                    (int) $room['id'],
                    $package ? (int) $package['id'] : null,
                    $start,
                    $end,
                    (int) $guestCount,
                    $quotedRate
                );
                header('Location: reservation.php?id=' . $created['id'] . '&created=1');
                exit;
            } catch (DomainException $exception) {
                $errors[] = $exception->getMessage();
            } catch (Throwable) {
                $errors[] = 'Unable to submit the reservation. Please try again.';
            }
        }
    }
}

$summaryStart = null;
$summaryEnd = null;
$summaryRate = null;
if ($room && $values['date'] !== '' && $values['start'] !== '') {
    try {
        $summaryStart = new DateTimeImmutable($values['date'] . ' ' . $values['start']);
        $summaryDuration = $values['duration'] !== '' ? (int) $values['duration'] : 60;
        $summaryEnd = $summaryStart->modify('+' . $summaryDuration . ' minutes');
        $summaryRate = (float) $room['hourly_rate'] * ($summaryDuration / 60);
    } catch (Exception) {
    }
}

ob_start();
?>
<a class="back-link" href="index.php">&larr; Browse rooms</a>

<section class="booking-layout">
    <div>
        <p class="eyebrow">New reservation</p>
        <h1>Book <?= $room ? View::e($room['name']) : 'a room' ?></h1>

        <?php if (!$room): ?>
            <div class="empty-state">
                <p>Select an active room before submitting a reservation.</p>
                <a class="button" href="index.php">Browse rooms</a>
            </div>
        <?php else: ?>
            <?php if ($errors): ?>
                <div class="notice error" role="alert">
                    <ul>
                        <?php foreach ($errors as $error): ?>
                            <li><?= View::e($error) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <form class="booking-form" method="post">
                <input type="hidden" name="csrf_token" value="<?= View::e(Auth::csrfToken()) ?>">

                <div class="field">
                    <label for="date">Booking date</label>
                    <input id="date" name="date" type="date" required value="<?= View::e($values['date']) ?>">
                </div>
                <div class="field">
                    <label for="start">Start time</label>
                    <input id="start" name="start" type="time" required value="<?= View::e($values['start']) ?>">
                </div>
                <div class="field">
                    <label for="duration">Duration</label>
                    <select id="duration" name="duration">
                        <?php foreach (array_values(array_unique(array_merge(range(60, max(60, intdiv($maxDuration, 60) * 60), 60), [$maxDuration]))) as $duration): ?>
                            <option value="<?= $duration ?>" <?= (int) $values['duration'] === $duration ? 'selected' : '' ?>>
                                <?= $duration / 60 ?> <?= $duration === 60 ? 'hour' : 'hours' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label for="package_id">Package <span>(optional)</span></label>
                    <select id="package_id" name="package_id">
                        <option value="">Hourly booking</option>
                        <?php foreach ($room['packages'] as $package): ?>
                            <option value="<?= (int) $package['id'] ?>" <?= (int) $values['package_id'] === (int) $package['id'] ? 'selected' : '' ?>>
                                <?= View::e($package['name']) ?> — <?= (int) $package['duration_minutes'] ?> min — ₱<?= number_format((float) $package['price'], 2) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label for="guest_count">Number of guests</label>
                    <input id="guest_count" name="guest_count" type="number" min="1" max="<?= (int) $room['capacity'] ?>" required value="<?= View::e($values['guest_count']) ?>">
                </div>

                <button class="button" type="submit">Submit reservation</button>
            </form>
        <?php endif; ?>
    </div>

    <?php if ($room): ?>
        <aside class="booking-summary">
            <p class="room-category"><?= View::e($room['category_name']) ?></p>
            <h2><?= View::e($room['name']) ?></h2>
            <p><?= View::e($room['floor_name']) ?> &middot; Capacity <?= (int) $room['capacity'] ?> guests</p>
            <p class="rate">₱<?= number_format((float) $room['hourly_rate'], 2) ?> <span>/ hour</span></p>

            <?php if (!empty($room['amenities'])): ?>
                <h3>Amenities</h3>
                <ul class="amenity-list">
                    <?php foreach ($room['amenities'] as $amenity): ?>
                        <li><?= View::e($amenity['name']) ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <?php if ($summaryStart && $summaryEnd): ?>
                <div class="reservation-summary">
                    <h3>Booking summary</h3>
                    <p><?= View::e($summaryStart->format('M j, Y')) ?></p>
                    <p><?= View::e($summaryStart->format('g:i A')) ?>–<?= View::e($summaryEnd->format('g:i A')) ?></p>
                    <p>Guests: <?= View::e($values['guest_count']) ?></p>
                    <strong>Estimated rate: ₱<?= number_format((float) $summaryRate, 2) ?></strong>
                    <p>Required deposit: ₱<?= number_format($requiredDeposit, 2) ?></p>
                </div>
            <?php endif; ?>

            <p class="status-note">New reservations remain pending until approved by staff.</p>
        </aside>
    <?php endif; ?>
</section>
<?php
View::layout('Reserve a room', ob_get_clean());
