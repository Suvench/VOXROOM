<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../src/Support/View.php';
require_once __DIR__ . '/../../src/Support/Auth.php';
require_once __DIR__ . '/../../src/Models/PaymentRepository.php';

$db = databaseConnection();
Auth::requireStaff($db);
$repository = new PaymentRepository($db);
$bookingId = filter_var(
    $_SERVER['REQUEST_METHOD'] === 'POST'
        ? ($_POST['booking_id'] ?? null)
        : ($_GET['booking_id'] ?? null),
    FILTER_VALIDATE_INT
);
$bookingId = $bookingId !== false && $bookingId !== null && $bookingId > 0
    ? (int) $bookingId
    : 0;
$booking = $bookingId > 0 ? $repository->booking($bookingId) : null;
$isManager = ($_SESSION['user']['role_name'] ?? '') === 'manager';
$errors = [];
$receiptNumber = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? trim((string) ($_POST['receipt_no'] ?? ''))
    : $repository->newReceiptNumber();
$type = trim((string) ($_POST['type'] ?? 'deposit'));
$method = trim((string) ($_POST['method'] ?? 'cash'));
$amount = trim((string) ($_POST['amount'] ?? ''));
$externalReference = trim((string) ($_POST['external_ref'] ?? ''));
$refundReason = trim((string) ($_POST['refund_reason'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::verifyCsrf($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please try again.';
    } elseif (!$booking) {
        $errors[] = 'Select a valid booking.';
    } else {
        try {
            $recorded = $repository->record(
                $bookingId,
                (int) $_SESSION['user']['id'],
                $receiptNumber,
                $type,
                $method,
                $amount,
                $externalReference,
                $refundReason
            );
            header(
                'Location: receipt.php?id=' . (int) $recorded['id']
                . (!empty($recorded['duplicate']) ? '&duplicate=1' : '')
            );
            exit;
        } catch (DomainException | InvalidArgumentException $exception) {
            $errors[] = $exception->getMessage();
        } catch (Throwable $exception) {
            error_log($exception->__toString());
            $errors[] = 'Unable to record the payment. No payment changes were saved.';
        }
    }
}

$money = static fn (int $cents): string => '₱' . number_format($cents / 100, 2);

ob_start();
?>
<section class="staff-page payment-entry-page">
    <div class="page-heading staff-heading">
        <div>
            <p class="eyebrow">Payment entry</p>
            <h1><?= $booking ? View::e($booking['reference']) : 'Booking not found' ?></h1>
        </div>
        <div class="staff-heading-actions">
            <a class="secondary-button" href="payments.php">Payment history</a>
        </div>
    </div>

    <?php if ($errors): ?>
        <div class="notice error" role="alert">
            <ul><?php foreach ($errors as $error): ?><li><?= View::e($error) ?></li><?php endforeach; ?></ul>
        </div>
        <?php if ($booking): ?>
            <p><a class="secondary-button" href="payment.php?booking_id=<?= (int) $booking['booking_id'] ?>">Reload form with a new receipt number</a></p>
        <?php endif; ?>
    <?php endif; ?>

    <?php if (!$booking): ?>
        <div class="empty-state">
            <h2>Booking not found</h2>
            <p class="muted">Choose an existing booking before recording a payment.</p>
            <a class="button" href="payments.php">Back to payments</a>
        </div>
    <?php else: ?>
        <div class="payment-entry-grid">
            <section class="payment-panel">
                <h2>Booking summary</h2>
                <dl class="reservation-summary-list">
                    <dt>Customer</dt><dd><?= View::e($booking['customer_name']) ?></dd>
                    <dt>Email</dt><dd><?= View::e($booking['customer_email'] ?: '—') ?></dd>
                    <dt>Phone</dt><dd><?= View::e($booking['customer_phone'] ?: '—') ?></dd>
                    <dt>Room</dt><dd><?= View::e($booking['room_name']) ?> (<?= View::e($booking['room_code']) ?>)</dd>
                    <dt>Booking status</dt><dd><?= View::e(ucwords(str_replace('_', ' ', $booking['booking_status']))) ?></dd>
                    <dt>Invoice</dt>
                    <dd>
                        <?php if ($booking['invoice_id'] !== null): ?>
                            <a href="invoice.php?id=<?= (int) $booking['invoice_id'] ?>"><?= View::e($booking['invoice_no']) ?></a>
                        <?php else: ?>
                            Not issued
                        <?php endif; ?>
                    </dd>
                    <dt>Net payments</dt><dd><?= $money((int) $booking['net_paid_cents']) ?></dd>
                    <?php if ($booking['invoice_total_cents'] !== null): ?>
                        <dt>Invoice total</dt><dd><?= $money((int) $booking['invoice_total_cents']) ?></dd>
                        <dt>Outstanding balance</dt><dd><?= $money((int) $booking['outstanding_cents']) ?></dd>
                        <?php if ((int) $booking['credit_cents'] > 0): ?>
                            <dt>Credit from overpayment</dt><dd><?= $money((int) $booking['credit_cents']) ?></dd>
                        <?php endif; ?>
                    <?php else: ?>
                        <dt>Invoice balance</dt><dd>Available after an invoice is issued</dd>
                    <?php endif; ?>
                </dl>
                <?php if ($booking['invoice_total_cents'] === null): ?>
                    <p class="muted">A deposit or payment can be recorded before invoice generation. It will be reflected in the invoice balance later.</p>
                <?php endif; ?>
            </section>

            <section class="payment-panel">
                <h2>Record transaction</h2>
                <form method="post" class="payment-entry-form">
                    <input type="hidden" name="csrf_token" value="<?= View::e(Auth::csrfToken()) ?>">
                    <input type="hidden" name="booking_id" value="<?= (int) $booking['booking_id'] ?>">
                    <input type="hidden" name="receipt_no" value="<?= View::e($receiptNumber) ?>">

                    <div class="field">
                        <label for="type">Payment type</label>
                        <select id="type" name="type" required>
                            <?php foreach (['deposit', 'payment'] as $paymentType): ?>
                                <option value="<?= $paymentType ?>" <?= $type === $paymentType ? 'selected' : '' ?>><?= View::e(ucfirst($paymentType)) ?></option>
                            <?php endforeach; ?>
                            <?php if ($isManager): ?>
                                <option value="refund" <?= $type === 'refund' ? 'selected' : '' ?>>Refund</option>
                            <?php endif; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="method">Method</label>
                        <select id="method" name="method" required>
                            <?php foreach (['cash', 'gcash', 'card', 'bank'] as $paymentMethod): ?>
                                <option value="<?= $paymentMethod ?>" <?= $method === $paymentMethod ? 'selected' : '' ?>><?= View::e(strtoupper($paymentMethod)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="amount">Amount</label>
                        <input id="amount" name="amount" type="number" min="0.01" max="99999999.99" step="0.01" value="<?= View::e($amount) ?>" required>
                    </div>
                    <div class="field">
                        <label for="external_ref">Transaction reference (optional)</label>
                        <input id="external_ref" name="external_ref" type="text" maxlength="60" value="<?= View::e($externalReference) ?>">
                    </div>
                    <?php if ($isManager): ?>
                        <div class="field">
                            <label for="refund_reason">Refund reason (required for refunds)</label>
                            <textarea id="refund_reason" name="refund_reason" rows="3" maxlength="1000"><?= View::e($refundReason) ?></textarea>
                        </div>
                    <?php endif; ?>
                    <p class="muted">Payment date is recorded automatically when submitted. Receipt number: <strong><?= View::e($receiptNumber) ?></strong></p>
                    <button class="button" type="submit">Record <?= $type === 'refund' ? 'refund' : 'payment' ?></button>
                </form>
            </section>
        </div>
    <?php endif; ?>
</section>
<?php
View::layout('Record payment', ob_get_clean());
