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
$success = '';
$customerSearch = trim((string) ($_GET['customer_search'] ?? ''));
$selectedId = filter_input(INPUT_GET, 'customer_id', FILTER_VALIDATE_INT);
$selectedId = $selectedId !== false && $selectedId !== null ? (int) $selectedId : 0;
$customers = $repository->customers($customerSearch);
$customer = $selectedId > 0 ? $repository->customerById($selectedId) : null;
$rooms = $repository->activeRooms();
$maxDuration = $repository->settingInteger('max_booking_duration_minutes', 480, 60, 1440);
$values = [
    'date' => trim((string) ($_POST['date'] ?? '')),
    'start' => trim((string) ($_POST['start'] ?? '')),
    'duration' => trim((string) ($_POST['duration'] ?? '60')),
    'guest_count' => trim((string) ($_POST['guest_count'] ?? '1')),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::verifyCsrf($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please try again.';
    } else {
        $customerId = filter_var($_POST['customer_id'] ?? null, FILTER_VALIDATE_INT);
        $roomId = filter_var($_POST['room_id'] ?? null, FILTER_VALIDATE_INT);
        $duration = filter_var($values['duration'], FILTER_VALIDATE_INT);
        $guestCount = filter_var($values['guest_count'], FILTER_VALIDATE_INT);

        if ($customerId === false || $customerId === null || !$repository->customerById((int) $customerId)) {
            $errors[] = 'Choose an existing customer. To register a new customer, use the customer registration workflow.';
        }
        $room = null;
        foreach ($rooms as $candidate) {
            if ((int) $candidate['id'] === (int) $roomId) {
                $room = $candidate;
                break;
            }
        }
        if (!$room) {
            $errors[] = 'Choose an active room currently marked available.';
        }
        if ($duration === false || $duration < 30 || $duration > $maxDuration) {
            $errors[] = 'Duration must be between 30 minutes and ' . $maxDuration . ' minutes.';
        }
        if ($guestCount === false || $guestCount < 1) {
            $errors[] = 'Guest count must be at least one.';
        } elseif ($room && $guestCount > (int) $room['capacity']) {
            $errors[] = 'Guest count exceeds the room capacity.';
        }
        if ($values['date'] === '' || $values['start'] === '') {
            $errors[] = 'Booking date and start time are required.';
        }

        if (!$errors) {
            try {
                $start = $repository->parseDateTime($values['date'], $values['start']);
                if ($start === null) {
                    throw new DomainException('Enter a valid booking date and start time.');
                }
                $end = $start->modify('+' . (int) $duration . ' minutes');
                $result = $repository->createWalkIn(
                    (int) $customerId,
                    (int) $roomId,
                    $start,
                    $end,
                    (int) $guestCount,
                    (int) $_SESSION['user']['id']
                );
                header('Location: booking.php?id=' . $result['id'] . '&created=walk_in');
                exit;
            } catch (DomainException $exception) {
                $errors[] = $exception->getMessage();
            } catch (Throwable) {
                $errors[] = 'Unable to create the walk-in booking. Please try again.';
            }
        }
    }
}

ob_start();
?>
<a class="back-link" href="bookings.php">&larr; Booking management</a>
<section class="walk-in-page">
    <p class="eyebrow">Internal operations</p>
    <h1>Create walk-in booking</h1>

    <?php if ($errors): ?>
        <div class="notice error" role="alert"><ul><?php foreach ($errors as $error): ?><li><?= View::e($error) ?></li><?php endforeach; ?></ul></div>
    <?php endif; ?>

    <section class="customer-picker">
        <h2>1. Select an existing customer</h2>
        <form class="customer-search" method="get">
            <div class="field">
                <label for="customer_search">Search by name, email, or phone</label>
                <input id="customer_search" name="customer_search" value="<?= View::e($customerSearch) ?>">
            </div>
            <button class="secondary-button" type="submit">Search customers</button>
        </form>

        <?php if ($customerSearch !== ''): ?>
            <div class="customer-results">
                <?php foreach ($customers as $result): ?>
                    <a class="customer-result <?= $customer && (int) $customer['id'] === (int) $result['id'] ? 'selected' : '' ?>"
                       href="walk-in.php?customer_id=<?= (int) $result['id'] ?>&customer_search=<?= rawurlencode($customerSearch) ?>">
                        <strong><?= View::e($result['full_name']) ?></strong>
                        <span><?= View::e($result['email'] ?: $result['phone'] ?: 'No contact details') ?></span>
                    </a>
                <?php endforeach; ?>
                <?php if (!$customers): ?><p class="muted">No matching customers found.</p><?php endif; ?>
            </div>
        <?php endif; ?>
        <p class="muted">New customer? <a href="../register.php">Use the existing customer registration workflow</a>, then return here.</p>
        <?php if ($customer): ?>
            <p class="selected-customer">Selected: <strong><?= View::e($customer['full_name']) ?></strong> — <?= View::e($customer['email'] ?: $customer['phone'] ?: 'No contact details') ?></p>
        <?php endif; ?>
    </section>

    <section class="walk-in-form-section">
        <h2>2. Booking details</h2>
        <form class="walk-in-form" method="post">
            <input type="hidden" name="csrf_token" value="<?= View::e(Auth::csrfToken()) ?>">
            <input type="hidden" name="customer_id" value="<?= $customer ? (int) $customer['id'] : '' ?>">
            <div class="field">
                <label for="room_id">Available room</label>
                <select id="room_id" name="room_id" required>
                    <option value="">Select room</option>
                    <?php foreach ($rooms as $room): ?>
                        <option value="<?= (int) $room['id'] ?>" <?= (int) ($_POST['room_id'] ?? 0) === (int) $room['id'] ? 'selected' : '' ?>>
                            <?= View::e($room['name']) ?> (<?= View::e($room['code']) ?>) — <?= View::e($room['category_name']) ?>, capacity <?= (int) $room['capacity'] ?>, ₱<?= number_format((float) $room['hourly_rate'], 2) ?>/hr
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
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
                    <?php foreach (array_values(array_unique(array_merge([30], range(60, max(60, intdiv($maxDuration, 60) * 60), 60), [$maxDuration]))) as $duration): ?>
                        <option value="<?= $duration ?>" <?= (int) $values['duration'] === $duration ? 'selected' : '' ?>>
                            <?= $duration >= 60 ? ($duration / 60) . ' hour' . ($duration > 60 ? 's' : '') : $duration . ' minutes' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="guest_count">Guest count</label>
                <input id="guest_count" name="guest_count" type="number" min="1" required value="<?= View::e($values['guest_count']) ?>">
            </div>
            <button class="button" type="submit" <?= !$customer ? 'disabled' : '' ?>>Create walk-in booking</button>
        </form>
        <p class="status-note">Walk-in bookings are saved as confirmed. Check in the customer from the staff check-in page when they arrive.</p>
    </section>
</section>
<?php
View::layout('Create walk-in booking', ob_get_clean());
