<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../src/Support/View.php';
require_once __DIR__ . '/../../src/Support/Auth.php';
require_once __DIR__ . '/../../src/Models/InvoiceRepository.php';

$db = databaseConnection();
Auth::requireStaff($db);
$repository = new InvoiceRepository($db);
$errors = [];
$success = isset($_GET['created']) && $_GET['created'] === '1'
    ? 'Invoice generated and finalized.'
    : '';
$discount = '0.00';
$discountReason = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $discount = trim((string) ($_POST['discount'] ?? '0.00'));
    $discountReason = trim((string) ($_POST['discount_reason'] ?? ''));
    if (!Auth::verifyCsrf($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please try again.';
    } else {
        $bookingId = filter_var($_POST['booking_id'] ?? null, FILTER_VALIDATE_INT);
        if ($bookingId === false || $bookingId === null || $bookingId < 1) {
            $errors[] = 'Select a valid completed booking.';
        } else {
            try {
                $invoiceId = $repository->generate(
                    (int) $bookingId,
                    (int) $_SESSION['user']['id'],
                    $discount,
                    $discountReason
                );
                header('Location: invoice.php?id=' . $invoiceId . '&created=1');
                exit;
            } catch (DomainException | InvalidArgumentException $exception) {
                $errors[] = $exception->getMessage();
            } catch (Throwable $exception) {
                error_log($exception->__toString());
                $errors[] = 'Unable to generate the invoice. No invoice changes were saved.';
            }
        }
    }
}

$completedBookings = $repository->completedBookingsWithoutInvoices();
$invoices = $repository->recentInvoices();
$isManager = ($_SESSION['user']['role_name'] ?? '') === 'manager';
$money = static fn (int $cents): string => '₱' . number_format($cents / 100, 2);

ob_start();
?>
<section class="staff-page invoice-management-page">
    <div class="page-heading staff-heading">
        <div>
            <p class="eyebrow">Internal operations</p>
            <h1>Invoices</h1>
            <p class="muted">Generate invoices for completed room sessions. Finalized invoices cannot be edited.</p>
        </div>
        <?php if ($isManager): ?>
            <div class="staff-heading-actions">
                <a class="secondary-button" href="../manager/billing.php">Payment records</a>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($success !== ''): ?>
        <div class="notice" role="status"><?= View::e($success) ?></div>
    <?php endif; ?>
    <?php if ($errors): ?>
        <div class="notice error" role="alert">
            <ul><?php foreach ($errors as $error): ?><li><?= View::e($error) ?></li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>

    <section class="invoice-panel">
        <h2>Completed sessions without invoices</h2>
        <?php if (!$completedBookings): ?>
            <p class="muted">There are no completed sessions waiting for an invoice.</p>
        <?php else: ?>
            <div class="booking-table-wrap">
                <table class="booking-table staff-booking-table invoice-table">
                    <thead>
                        <tr>
                            <th>Booking</th>
                            <th>Customer</th>
                            <th>Room</th>
                            <th>Completed</th>
                            <th>Booking type</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($completedBookings as $booking): ?>
                            <tr>
                                <td><strong><?= View::e($booking['reference']) ?></strong></td>
                                <td><?= View::e($booking['customer_name']) ?></td>
                                <td><?= View::e($booking['room_name']) ?> <span>(<?= View::e($booking['room_code']) ?>)</span></td>
                                <td><?= View::e((new DateTimeImmutable($booking['ended_at']))->format('M j, Y g:i A')) ?></td>
                                <td><?= View::e($booking['package_name'] ?: 'Hourly') ?></td>
                                <td>
                                    <form method="post" class="invoice-generate-form">
                                        <input type="hidden" name="csrf_token" value="<?= View::e(Auth::csrfToken()) ?>">
                                        <input type="hidden" name="booking_id" value="<?= (int) $booking['booking_id'] ?>">
                                        <?php if ($isManager): ?>
                                            <div class="invoice-discount-fields">
                                                <label>
                                                    Manager discount
                                                    <input name="discount" type="number" min="0" max="99999999.99" step="0.01" value="0.00">
                                                </label>
                                                <label>
                                                    Reason (required for a discount)
                                                    <input name="discount_reason" type="text" maxlength="1000">
                                                </label>
                                            </div>
                                        <?php endif; ?>
                                        <button class="button" type="submit">Generate invoice</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <section class="invoice-panel">
        <h2>Recent invoices</h2>
        <?php if (!$invoices): ?>
            <p class="muted">No invoices have been generated.</p>
        <?php else: ?>
            <div class="booking-table-wrap">
                <table class="booking-table staff-booking-table invoice-table">
                    <thead>
                        <tr>
                            <th>Invoice</th>
                            <th>Booking</th>
                            <th>Customer</th>
                            <th>Total</th>
                            <th>Net paid</th>
                            <th>Balance</th>
                            <th>Status</th>
                            <th>Created</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($invoices as $invoice): ?>
                            <tr>
                                <td><a href="invoice.php?id=<?= (int) $invoice['id'] ?>"><?= View::e($invoice['invoice_no']) ?></a></td>
                                <td><?= View::e($invoice['reference']) ?></td>
                                <td><?= View::e($invoice['customer_name']) ?></td>
                                <td><?= $money((int) $invoice['total_cents']) ?></td>
                                <td><?= $money((int) $invoice['net_paid_cents']) ?></td>
                                <td><?= $money((int) $invoice['outstanding_cents']) ?></td>
                                <td><?= View::e(ucfirst($invoice['current_status'])) ?></td>
                                <td><?= View::e((new DateTimeImmutable($invoice['created_at']))->format('M j, Y g:i A')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</section>
<?php
View::layout('Invoices', ob_get_clean());
