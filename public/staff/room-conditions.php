<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../src/Support/View.php';
require_once __DIR__ . '/../../src/Support/Auth.php';
require_once __DIR__ . '/../../src/Models/StaffRoomOperationsRepository.php';

$db = databaseConnection();
Auth::requireStaff($db);
$repository = new StaffRoomOperationsRepository($db);
$errors = [];
$success = isset($_GET['updated']) && $_GET['updated'] === '1'
    ? 'Room condition update saved.'
    : '';

$parseDateTime = static function (string $value): ?DateTimeImmutable {
    if ($value === '') {
        return null;
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value);
    $issues = DateTimeImmutable::getLastErrors();
    if (
        !$date
        || ($issues !== false && ($issues['warning_count'] > 0 || $issues['error_count'] > 0))
        || $date->format('Y-m-d\TH:i') !== $value
    ) {
        return null;
    }

    return $date;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::verifyCsrf($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please reload and try again.';
    } else {
        $action = trim((string) ($_POST['action'] ?? ''));
        $staffId = (int) $_SESSION['user']['id'];

        try {
            if ($action === 'mark_cleaning' || $action === 'begin_cleaning' || $action === 'finish_cleaning') {
                $roomId = filter_var($_POST['room_id'] ?? null, FILTER_VALIDATE_INT);
                if ($roomId === false || $roomId === null || $roomId < 1) {
                    throw new InvalidArgumentException('Select a valid room.');
                }

                if ($action === 'mark_cleaning') {
                    $repository->markNeedsCleaning((int) $roomId, $staffId);
                } elseif ($action === 'begin_cleaning') {
                    $repository->beginCleaning((int) $roomId, $staffId);
                } else {
                    $repository->finishCleaning((int) $roomId, $staffId);
                }
            } elseif ($action === 'create_maintenance') {
                $roomId = filter_var($_POST['room_id'] ?? null, FILTER_VALIDATE_INT);
                $status = trim((string) ($_POST['status'] ?? ''));
                $startValue = trim((string) ($_POST['start_at'] ?? ''));
                $endValue = trim((string) ($_POST['end_at'] ?? ''));
                $start = $parseDateTime($startValue);
                $end = $parseDateTime($endValue);
                if ($roomId === false || $roomId === null || $roomId < 1) {
                    throw new InvalidArgumentException('Select a valid room for maintenance.');
                }
                if ($startValue !== '' && $start === null) {
                    throw new InvalidArgumentException('Enter a valid maintenance start date and time.');
                }
                if ($endValue !== '' && $end === null) {
                    throw new InvalidArgumentException('Enter a valid maintenance end date and time.');
                }

                $repository->createMaintenance(
                    (int) $roomId,
                    (string) ($_POST['issue'] ?? ''),
                    $status,
                    $start,
                    $end,
                    $staffId
                );
            } elseif ($action === 'resolve_maintenance') {
                $maintenanceId = filter_var($_POST['maintenance_id'] ?? null, FILTER_VALIDATE_INT);
                if ($maintenanceId === false || $maintenanceId === null || $maintenanceId < 1) {
                    throw new InvalidArgumentException('Select a valid maintenance record.');
                }
                $repository->resolveMaintenance((int) $maintenanceId, $staffId);
            } elseif ($action === 'release_maintenance') {
                $roomId = filter_var($_POST['room_id'] ?? null, FILTER_VALIDATE_INT);
                if ($roomId === false || $roomId === null || $roomId < 1) {
                    throw new InvalidArgumentException('Select a valid room.');
                }
                $repository->releaseRoomAfterMaintenance((int) $roomId, $staffId);
            } else {
                throw new InvalidArgumentException('Select a valid room operation.');
            }

            header('Location: room-conditions.php?updated=1');
            exit;
        } catch (DomainException | InvalidArgumentException $exception) {
            $errors[] = $exception->getMessage();
        } catch (Throwable $exception) {
            error_log('Room condition operation failed: ' . $exception->getMessage());
            $errors[] = 'Unable to save this room operation. Please try again.';
        }
    }
}

$rooms = $repository->rooms();
$maintenanceRecords = $repository->maintenanceRecords();
$turnoverMinutes = $repository->turnoverMinutes();
$csrf = Auth::csrfToken();

ob_start();
?>
<section class="staff-page room-conditions-page">
    <div class="page-heading staff-heading">
        <div>
            <p class="eyebrow">Internal operations</p>
            <h1>Room cleaning &amp; maintenance</h1>
            <p class="muted">Room turnover buffer: <?= $turnoverMinutes ?> minutes. New bookings and check-ins honor this interval.</p>
        </div>
        <a class="secondary-button" href="sessions.php">Active room sessions</a>
    </div>

    <?php if ($success !== ''): ?>
        <div class="notice" role="status"><?= View::e($success) ?></div>
    <?php endif; ?>
    <?php if ($errors): ?>
        <div class="notice error" role="alert">
            <ul><?php foreach ($errors as $error): ?><li><?= View::e($error) ?></li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>

    <section class="manager-panel">
        <h2>Room operational status</h2>
        <div class="booking-table-wrap">
            <table class="booking-table staff-booking-table">
                <thead>
                    <tr><th>Room</th><th>Floor</th><th>Room status</th><th>Cleaning / maintenance</th><th>Action</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($rooms as $room): ?>
                        <tr>
                            <td>
                                <strong><?= View::e($room['name']) ?></strong>
                                <br><span><?= View::e($room['code']) ?></span>
                            </td>
                            <td><?= View::e($room['floor_name']) ?></td>
                            <td>
                                <?= View::e(ucfirst($room['status'])) ?>
                                <?= !(int) $room['is_active'] ? ' · Unavailable (inactive)' : '' ?>
                            </td>
                            <td>
                                <?php if ($room['active_cleaning_id'] !== null): ?>
                                    Cleaning in progress
                                <?php elseif ($room['status'] === 'cleaning'): ?>
                                    Needs cleaning
                                <?php elseif ($room['maintenance_issue'] !== null): ?>
                                    <?= View::e($room['maintenance_issue']) ?>
                                    <?php if ($room['active_maintenance_id'] !== null): ?> · Active<?php else: ?> · Scheduled<?php endif; ?>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($room['status'] === 'available'): ?>
                                    <form method="post">
                                        <input type="hidden" name="csrf_token" value="<?= View::e($csrf) ?>">
                                        <input type="hidden" name="room_id" value="<?= (int) $room['id'] ?>">
                                        <button class="secondary-button" type="submit" name="action" value="mark_cleaning">Needs cleaning</button>
                                    </form>
                                <?php elseif ($room['status'] === 'cleaning'): ?>
                                    <form method="post">
                                        <input type="hidden" name="csrf_token" value="<?= View::e($csrf) ?>">
                                        <input type="hidden" name="room_id" value="<?= (int) $room['id'] ?>">
                                        <button class="secondary-button" type="submit" name="action" value="<?= $room['active_cleaning_id'] === null ? 'begin_cleaning' : 'finish_cleaning' ?>">
                                            <?= $room['active_cleaning_id'] === null ? 'Begin cleaning' : 'Finish cleaning' ?>
                                        </button>
                                    </form>
                                <?php elseif ($room['status'] === 'maintenance' && $room['active_maintenance_id'] === null): ?>
                                    <form method="post">
                                        <input type="hidden" name="csrf_token" value="<?= View::e($csrf) ?>">
                                        <input type="hidden" name="room_id" value="<?= (int) $room['id'] ?>">
                                        <button class="secondary-button" type="submit" name="action" value="release_maintenance">Mark available</button>
                                    </form>
                                <?php else: ?>
                                    <span class="muted">No room-care action</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$rooms): ?>
                        <tr><td colspan="5" class="table-empty">No rooms are configured.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="manager-panel">
        <h2>Record maintenance</h2>
        <form class="manager-form manager-form-grid" method="post">
            <input type="hidden" name="csrf_token" value="<?= View::e($csrf) ?>">
            <input type="hidden" name="action" value="create_maintenance">
            <div class="field">
                <label for="room_id">Room</label>
                <select id="room_id" name="room_id" required>
                    <option value="">Select a room</option>
                    <?php foreach ($rooms as $room): ?>
                        <option value="<?= (int) $room['id'] ?>"><?= View::e($room['name']) ?> (<?= View::e($room['code']) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="issue">Maintenance description</label>
                <input id="issue" name="issue" maxlength="255" required>
            </div>
            <div class="field">
                <label for="maintenance_status">Status</label>
                <select id="maintenance_status" name="status" required>
                    <option value="ongoing">Ongoing now</option>
                    <option value="scheduled">Scheduled</option>
                </select>
            </div>
            <div class="field">
                <label for="start_at">Scheduled start</label>
                <input id="start_at" name="start_at" type="datetime-local" value="<?= View::e(date('Y-m-d\TH:i', time() + 3600)) ?>">
            </div>
            <div class="field">
                <label for="end_at">Scheduled end <span>(optional)</span></label>
                <input id="end_at" name="end_at" type="datetime-local">
            </div>
            <div class="manager-form-actions">
                <button class="button" type="submit">Save maintenance record</button>
            </div>
        </form>
        <p class="muted">Ongoing work starts now. Scheduled work must begin in the future. The responsible staff member is recorded from the signed-in account.</p>
    </section>

    <section class="manager-panel">
        <h2>Maintenance history</h2>
        <div class="booking-table-wrap">
            <table class="booking-table staff-booking-table">
                <thead>
                    <tr><th>Room</th><th>Description</th><th>Start</th><th>End</th><th>Status</th><th>Reported by</th><th>Action</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($maintenanceRecords as $record): ?>
                        <tr>
                            <td><?= View::e($record['room_name']) ?> <span>(<?= View::e($record['room_code']) ?>)</span></td>
                            <td><?= View::e($record['issue']) ?></td>
                            <td><?= View::e((new DateTimeImmutable($record['start_at']))->format('M j, Y g:i A')) ?></td>
                            <td><?= $record['end_at'] ? View::e((new DateTimeImmutable($record['end_at']))->format('M j, Y g:i A')) : 'Open' ?></td>
                            <td><?= View::e(ucfirst($record['status'])) ?></td>
                            <td><?= View::e($record['reported_name']) ?></td>
                            <td>
                                <?php if ($record['status'] === 'ongoing'): ?>
                                    <form method="post">
                                        <input type="hidden" name="csrf_token" value="<?= View::e($csrf) ?>">
                                        <input type="hidden" name="maintenance_id" value="<?= (int) $record['id'] ?>">
                                        <button class="secondary-button" type="submit" name="action" value="resolve_maintenance">Resolve &amp; release</button>
                                    </form>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$maintenanceRecords): ?>
                        <tr><td colspan="7" class="table-empty">No maintenance records.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</section>
<?php
View::layout('Room cleaning & maintenance', ob_get_clean());
