<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../src/Support/View.php';
require_once __DIR__ . '/../../src/Support/Auth.php';
require_once __DIR__ . '/../../src/Models/BookingRepository.php';
require_once __DIR__ . '/../../src/Models/SessionExtensionRepository.php';

Auth::requireStaff(databaseConnection());

$db = databaseConnection();
$repository = new SessionExtensionRepository($db, new BookingRepository($db));
$errors = [];
$success = isset($_GET['handled']) && $_GET['handled'] === '1'
    ? 'Extension request processed.'
    : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::verifyCsrf($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please try again.';
    } else {
        $requestId = filter_var($_POST['request_id'] ?? null, FILTER_VALIDATE_INT);
        $decision = trim((string) ($_POST['decision'] ?? ''));
        if ($requestId === false || $requestId === null || $requestId < 1) {
            $errors[] = 'Select a valid extension request.';
        } elseif (!in_array($decision, ['approved', 'rejected'], true)) {
            $errors[] = 'Select whether to approve or reject the extension request.';
        } else {
            try {
                $repository->resolveRequest(
                    (int) $requestId,
                    $decision,
                    (int) $_SESSION['user']['id']
                );
                header('Location: extensions.php?handled=1');
                exit;
            } catch (DomainException | InvalidArgumentException $exception) {
                $errors[] = $exception->getMessage();
            } catch (Throwable) {
                $errors[] = 'Unable to process the extension request. Please try again.';
            }
        }
    }
}

$requests = $repository->pendingRequests();
$history = $repository->approvedHistory();

ob_start();
?>
<section class="staff-page extension-management-page">
    <div class="page-heading staff-heading">
        <div>
            <p class="eyebrow">Internal operations</p>
            <h1>Session extension requests</h1>
            <p class="muted">Approvals recheck room availability, operating hours, and the maximum session duration.</p>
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
        <h2>Pending requests</h2>
        <div class="booking-table-wrap">
            <table class="booking-table staff-booking-table extension-table">
                <thead>
                    <tr>
                        <th>Booking</th>
                        <th>Customer</th>
                        <th>Room</th>
                        <th>Current scheduled end</th>
                        <th>Requested time</th>
                        <th>Estimated charge</th>
                        <th>Requested at</th>
                        <th>Decision</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($requests as $request): ?>
                        <?php
                        $canApprove = $request['requested_minutes'] !== null
                            && $request['session_id'] !== null
                            && $request['booking_status'] === 'checked_in';
                        ?>
                        <tr>
                            <td><strong><?= View::e($request['reference']) ?></strong></td>
                            <td>
                                <?= View::e($request['customer_name']) ?>
                                <?php if ($request['customer_email']): ?><br><span><?= View::e($request['customer_email']) ?></span><?php endif; ?>
                            </td>
                            <td><?= View::e($request['room_name']) ?> <span>(<?= View::e($request['room_code']) ?>)</span></td>
                            <td>
                                <?= $request['scheduled_end']
                                    ? View::e((new DateTimeImmutable($request['scheduled_end']))->format('M j, Y g:i A'))
                                    : 'No active session' ?>
                            </td>
                            <td>
                                <?= $request['requested_minutes'] !== null
                                    ? (int) $request['requested_minutes'] . ' minutes'
                                    : 'Invalid request details' ?>
                            </td>
                            <td>
                                <?= $request['estimated_fee'] !== null
                                    ? '₱' . number_format((float) $request['estimated_fee'], 2)
                                    : '—' ?>
                            </td>
                            <td><?= View::e((new DateTimeImmutable($request['created_at']))->format('M j, Y g:i A')) ?></td>
                            <td>
                                <?php if ($canApprove): ?>
                                    <form class="extension-decision-form" method="post">
                                        <input type="hidden" name="csrf_token" value="<?= View::e(Auth::csrfToken()) ?>">
                                        <input type="hidden" name="request_id" value="<?= (int) $request['request_id'] ?>">
                                        <button class="button" type="submit" name="decision" value="approved">Approve</button>
                                    </form>
                                <?php else: ?>
                                    <span class="muted">Cannot approve</span>
                                <?php endif; ?>
                                <form class="extension-decision-form" method="post">
                                    <input type="hidden" name="csrf_token" value="<?= View::e(Auth::csrfToken()) ?>">
                                    <input type="hidden" name="request_id" value="<?= (int) $request['request_id'] ?>">
                                    <button class="secondary-button" type="submit" name="decision" value="rejected">Reject</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$requests): ?>
                        <tr><td colspan="8" class="table-empty">There are no pending extension requests.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="manager-panel">
        <h2>Approved extension history</h2>
        <div class="booking-table-wrap">
            <table class="booking-table staff-booking-table extension-history-table">
                <thead>
                    <tr><th>Booking</th><th>Customer</th><th>Room</th><th>Additional time</th><th>Charge</th><th>Approved by</th><th>Approved at</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($history as $extension): ?>
                        <tr>
                            <td><strong><?= View::e($extension['reference']) ?></strong></td>
                            <td><?= View::e($extension['customer_name']) ?></td>
                            <td><?= View::e($extension['room_name']) ?> <span>(<?= View::e($extension['room_code']) ?>)</span></td>
                            <td><?= (int) $extension['minutes'] ?> minutes</td>
                            <td>₱<?= number_format((float) $extension['fee'], 2) ?></td>
                            <td><?= View::e($extension['approved_by_name']) ?></td>
                            <td><?= View::e((new DateTimeImmutable($extension['created_at']))->format('M j, Y g:i A')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$history): ?>
                        <tr><td colspan="7" class="table-empty">No approved extensions have been recorded.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</section>
<?php
View::layout('Session extension requests', ob_get_clean());
