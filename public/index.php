<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../src/Support/View.php';
require_once __DIR__ . '/../src/Support/Auth.php';
require_once __DIR__ . '/../src/Models/RoomRepository.php';

$category = isset($_GET['category']) ? trim((string) $_GET['category']) : null;
$search = isset($_GET['search']) ? trim((string) $_GET['search']) : null;
$date = isset($_GET['date']) ? trim((string) $_GET['date']) : '';
$startTime = isset($_GET['start']) ? trim((string) $_GET['start']) : '';
$endTime = isset($_GET['end']) ? trim((string) $_GET['end']) : '';

$repository = new RoomRepository(databaseConnection());
$rooms = $repository->findAll($category, $search);
$categories = $repository->categories();

$availability = null;
if ($date !== '' && $startTime !== '' && $endTime !== '') {
    try {
        $start = new DateTimeImmutable($date . ' ' . $startTime);
        $end = new DateTimeImmutable($date . ' ' . $endTime);
        if ($end <= $start) {
            $availabilityError = 'End time must be after start time.';
        } else {
            $availability = [
                'start' => $start,
                'end' => $end,
            ];
            if (!$repository->isWithinOperatingHours($start, $end)) {
                $availabilityError = 'The selected time is outside operating hours.';
            }
        }
    } catch (Exception) {
        $availabilityError = 'Enter a valid date and time.';
    }
}

ob_start();
?>
<section class="page-heading">
    <div>
        <p class="eyebrow">Room selection</p>
        <h1>Available rooms</h1>
    </div>
</section>

<form class="filter-bar" method="get" action="index.php">
    <div class="field search-field">
        <label for="search">Search</label>
        <input id="search" name="search" type="search" value="<?= View::e($search) ?>" placeholder="Room name or code">
    </div>
    <div class="field">
        <label for="category">Category</label>
        <select id="category" name="category">
            <option value="">All categories</option>
            <?php foreach ($categories as $item): ?>
                <option value="<?= View::e($item['name']) ?>" <?= $category === $item['name'] ? 'selected' : '' ?>>
                    <?= View::e($item['name']) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field">
        <label for="date">Date</label>
        <input id="date" name="date" type="date" value="<?= View::e($date) ?>">
    </div>
    <div class="field">
        <label for="start">Start</label>
        <input id="start" name="start" type="time" value="<?= View::e($startTime) ?>">
    </div>
    <div class="field">
        <label for="end">End</label>
        <input id="end" name="end" type="time" value="<?= View::e($endTime) ?>">
    </div>
    <button class="button" type="submit">Find rooms</button>
</form>

<?php if (isset($availabilityError)): ?>
    <div class="notice error"><?= View::e($availabilityError) ?></div>
<?php elseif ($availability !== null): ?>
    <div class="notice">
        Availability for <?= View::e($availability['start']->format('M j, Y')) ?>
        from <?= View::e($availability['start']->format('g:i A')) ?>
        to <?= View::e($availability['end']->format('g:i A')) ?>
    </div>
<?php endif; ?>

<div class="room-grid">
    <?php foreach ($rooms as $room): ?>
        <?php
        $available = true;
        if ($availability !== null && !isset($availabilityError)) {
            $available = $repository->isAvailable((int) $room['id'], $availability['start'], $availability['end']);
        }
        if ($room['status'] !== 'available') {
            $available = false;
        }
        ?>
        <?php if (!($availability !== null && !$available)): ?>
            <article class="room-card">
                <?php if (!empty($room['primary_image'])): ?>
                    <img class="room-image" src="<?= View::e($room['primary_image']) ?>" alt="<?= View::e($room['name']) ?>">
                <?php else: ?>
                    <div class="room-image room-image-placeholder" aria-hidden="true"><?= View::e(substr($room['code'], 0, 1)) ?></div>
                <?php endif; ?>
                <div class="room-card-body">
                    <div class="room-card-heading">
                        <div>
                            <p class="room-category"><?= View::e($room['category_name']) ?></p>
                            <h2><?= View::e($room['name']) ?></h2>
                        </div>
                        <span class="status <?= $available ? 'status-open' : 'status-unavailable' ?>">
                            <?= $available ? 'Available' : 'Unavailable' ?>
                        </span>
                    </div>
                    <p class="room-meta"><?= View::e($room['floor_name']) ?> &middot; Capacity <?= View::e($room['capacity']) ?></p>
                    <p class="rate">₱<?= number_format((float) $room['hourly_rate'], 2) ?> <span>/ hour</span></p>
                    <?php if (!empty($room['amenities'])): ?>
                        <p class="amenities"><?= View::e(str_replace('|', ' · ', $room['amenities'])) ?></p>
                    <?php endif; ?>
                    <a class="text-link" href="room.php?id=<?= (int) $room['id'] ?>">View room details</a>
                    <a class="text-link booking-link" href="booking.php?room_id=<?= (int) $room['id'] ?>">Reserve room</a>
                </div>
            </article>
        <?php endif; ?>
    <?php endforeach; ?>
</div>

<?php if (count($rooms) === 0): ?>
    <div class="empty-state">No rooms match the selected filters.</div>
<?php endif; ?>

<?php
View::layout('Rooms', ob_get_clean());
