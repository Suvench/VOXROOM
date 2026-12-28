<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../src/Support/View.php';
require_once __DIR__ . '/../src/Support/Auth.php';
require_once __DIR__ . '/../src/Models/RoomRepository.php';

$roomId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$room = null;

if ($roomId !== false && $roomId !== null) {
    $room = (new RoomRepository(databaseConnection()))->findById((int) $roomId);
}

ob_start();

if (!$room): ?>
    <div class="empty-state">
        <h1>Room not found</h1>
        <p>The room may be inactive or does not exist.</p>
        <a class="button" href="index.php">Back to rooms</a>
    </div>
<?php else: ?>
    <a class="back-link" href="index.php">&larr; Back to rooms</a>

    <section class="room-detail">
        <div class="room-detail-media">
            <?php if (!empty($room['images'])): ?>
                <?php foreach ($room['images'] as $image): ?>
                    <img src="<?= View::e($image['file_path']) ?>" alt="<?= View::e($room['name']) ?>">
                <?php endforeach; ?>
            <?php else: ?>
                <div class="room-image-placeholder detail-placeholder" aria-hidden="true"><?= View::e(substr($room['code'], 0, 1)) ?></div>
            <?php endif; ?>
        </div>

        <div class="room-detail-info">
            <p class="room-category"><?= View::e($room['category_name']) ?></p>
            <h1><?= View::e($room['name']) ?></h1>
            <p class="room-code"><?= View::e($room['code']) ?></p>
            <p><?= View::e($room['floor_name']) ?> &middot; Capacity <?= View::e($room['capacity']) ?> guests</p>

            <div class="detail-rates">
                <div>
                    <span>Hourly rate</span>
                    <strong>₱<?= number_format((float) $room['hourly_rate'], 2) ?></strong>
                </div>
                <div>
                    <span>Extension rate</span>
                    <strong>₱<?= number_format((float) $room['extension_rate'], 2) ?></strong>
                </div>
            </div>

            <?php if (!empty($room['description'])): ?>
                <h2>Description</h2>
                <p><?= nl2br(View::e($room['description'])) ?></p>
            <?php endif; ?>

            <?php if (!empty($room['amenities'])): ?>
                <h2>Amenities</h2>
                <ul class="amenity-list">
                    <?php foreach ($room['amenities'] as $amenity): ?>
                        <li><?= View::e($amenity['name']) ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <div class="reservation-note">
                Login or registration is required to submit a reservation.
                <p><a class="button" href="booking.php?room_id=<?= (int) $room['id'] ?>">Reserve this room</a></p>
            </div>
        </div>
    </section>
<?php endif;

View::layout($room['name'] ?? 'Room not found', ob_get_clean());
