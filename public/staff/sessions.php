<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../src/Support/View.php';
require_once __DIR__ . '/../../src/Support/Auth.php';
require_once __DIR__ . '/../../src/Models/StaffRoomSessionRepository.php';

Auth::requireStaff(databaseConnection());

$repository = new StaffRoomSessionRepository(databaseConnection());
$errors = [];
$success = isset($_GET['ended']) && $_GET['ended'] === '1'
    ? 'Room session ended. The room was released for cleaning or maintenance.'
    : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::verifyCsrf($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please try again.';
    } else {
        $sessionId = filter_var($_POST['session_id'] ?? null, FILTER_VALIDATE_INT);
        if ($sessionId === false || $sessionId === null || $sessionId < 1) {
            $errors[] = 'Select a valid room session to end.';
        } else {
            try {
                $repository->endSession((int) $sessionId, (int) $_SESSION['user']['id']);
                header('Location: sessions.php?ended=1');
                exit;
            } catch (DomainException | InvalidArgumentException $exception) {
                $errors[] = $exception->getMessage();
            } catch (Throwable) {
                $errors[] = 'Unable to end this room session. Please try again.';
            }
        }
    }
}

$sessions = $repository->activeSessions();
$formatDuration = static function (int $seconds): string {
    $minutes = intdiv(max(0, $seconds), 60);
    $hours = intdiv($minutes, 60);
    $remainingMinutes = $minutes % 60;

    return $hours > 0
        ? $hours . 'h ' . $remainingMinutes . 'm'
        : $remainingMinutes . 'm';
};

ob_start();
?>
<section class="staff-page room-sessions-page">
    <div class="page-heading staff-heading">
        <div>
            <p class="eyebrow">Internal operations</p>
            <h1>Active room sessions</h1>
            <p class="muted">Elapsed, remaining, and overdue time use recorded session timestamps.</p>
        </div>
        <div class="staff-heading-actions">
            <a class="secondary-button" href="extensions.php">Extension requests</a>
            <a class="secondary-button" href="check-in.php">Check-in and room assignment</a>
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

    <div class="booking-table-wrap">
        <table class="booking-table staff-booking-table session-table">
            <thead>
                <tr>
                    <th>Room</th>
                    <th>Customer</th>
                    <th>Booking reference</th>
                    <th>Checked in</th>
                    <th>Scheduled end</th>
                    <th>Elapsed</th>
                    <th>Remaining</th>
                    <th>Session status</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($sessions as $session): ?>
                    <?php
                    $remainingSeconds = $session['remaining_seconds'] !== null
                        ? (int) $session['remaining_seconds']
                        : null;
                    $overdue = (int) $session['is_overdue'] === 1;
                    ?>
                    <tr>
                        <td><?= View::e($session['room_name']) ?> <span>(<?= View::e($session['room_code']) ?>)</span></td>
                        <td><?= View::e($session['customer_name']) ?></td>
                        <td><strong><?= View::e($session['reference']) ?></strong></td>
                        <td><?= View::e((new DateTimeImmutable($session['checked_in_at']))->format('M j, Y g:i A')) ?></td>
                        <td>
                            <?= $session['scheduled_end']
                                ? View::e((new DateTimeImmutable($session['scheduled_end']))->format('M j, Y g:i A'))
                                : 'Not scheduled' ?>
                        </td>
                        <td><?= $formatDuration((int) $session['elapsed_seconds']) ?></td>
                        <td>
                            <?php if ($remainingSeconds === null): ?>
                                Not scheduled
                            <?php elseif ($remainingSeconds < 0): ?>
                                Overdue by <?= $formatDuration(abs($remainingSeconds)) ?>
                            <?php elseif ($remainingSeconds === 0): ?>
                                Due now
                            <?php else: ?>
                                <?= $formatDuration($remainingSeconds) ?>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="booking-status <?= $overdue ? 'session-status-overdue' : 'session-status-active' ?>">
                                <?= $overdue ? 'Overdue' : 'Active' ?>
                            </span>
                        </td>
                        <td>
                            <form method="post">
                                <input type="hidden" name="csrf_token" value="<?= View::e(Auth::csrfToken()) ?>">
                                <input type="hidden" name="session_id" value="<?= (int) $session['id'] ?>">
                                <button class="secondary-button" type="submit">End session</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$sessions): ?>
                    <tr><td colspan="9" class="table-empty">There are no active room sessions.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
<?php
View::layout('Active room sessions', ob_get_clean());
