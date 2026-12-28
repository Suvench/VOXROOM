<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../src/Support/View.php';
require_once __DIR__ . '/../../src/Support/Auth.php';
require_once __DIR__ . '/../../src/Models/PaymentRepository.php';

Auth::requireStaff(databaseConnection());
$paymentId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$paymentId = $paymentId !== false && $paymentId !== null ? (int) $paymentId : 0;
$repository = new PaymentRepository(databaseConnection());
$payment = $paymentId > 0 ? $repository->receipt($paymentId) : null;
$money = static fn (int $cents): string => '₱' . number_format($cents / 100, 2);

if (!$payment) {
    http_response_code(404);
}

ob_start();
?>
<section class="staff-page receipt-page">
    <div class="page-heading staff-heading receipt-actions">
        <div>
            <p class="eyebrow">Payment record</p>
            <h1><?= $payment ? View::e($payment['receipt_no']) : 'Receipt not found' ?></h1>
        </div>
        <div class="staff-heading-actions">
            <a class="secondary-button" href="payments.php">Payment history</a>
            <?php if ($payment): ?>
                <a class="secondary-button" href="payment.php?booking_id=<?= (int) $payment['booking_id'] ?>">Record another transaction</a>
                <button class="button" type="button" onclick="window.print()">Print receipt</button>
            <?php endif; ?>
        </div>
    </div>

    <?php if (isset($_GET['duplicate']) && $_GET['duplicate'] === '1' && $payment): ?>
        <div class="notice receipt-actions" role="status">This submission was already recorded. No duplicate payment was created.</div>
    <?php endif; ?>

    <?php if (!$payment): ?>
        <div class="empty-state">
            <h2>Receipt not found</h2>
            <p class="muted">The receipt link is invalid or the payment record does not exist.</p>
            <a class="button" href="payments.php">Back to payment history</a>
        </div>
    <?php else: ?>
        <article class="payment-receipt">
            <header class="receipt-document-header">
                <div>
                    <p class="eyebrow"><?= $payment['type'] === 'refund' ? 'Refund receipt' : 'Payment receipt' ?></p>
                    <h2><?= View::e(APP_NAME) ?></h2>
                </div>
                <dl>
                    <dt>Receipt number</dt><dd><?= View::e($payment['receipt_no']) ?></dd>
                    <dt>Payment date</dt><dd><?= View::e((new DateTimeImmutable($payment['created_at']))->format('M j, Y g:i A')) ?></dd>
                    <dt>Recorded by</dt><dd><?= View::e($payment['received_by_name']) ?></dd>
                </dl>
            </header>

            <div class="invoice-customer-grid">
                <section>
                    <h3>Customer</h3>
                    <p><strong><?= View::e($payment['customer_name']) ?></strong></p>
                    <p><?= View::e($payment['customer_email'] ?: '—') ?></p>
                    <p><?= View::e($payment['customer_phone'] ?: '—') ?></p>
                </section>
                <section>
                    <h3>Booking</h3>
                    <p>Reference: <strong><?= View::e($payment['reference']) ?></strong></p>
                    <p>Room: <?= View::e($payment['room_name']) ?> (<?= View::e($payment['room_code']) ?>)</p>
                    <p>Status: <?= View::e(ucwords(str_replace('_', ' ', $payment['booking_status']))) ?></p>
                    <?php if ($payment['invoice_id'] !== null): ?>
                        <p>Invoice: <a href="invoice.php?id=<?= (int) $payment['invoice_id'] ?>"><?= View::e($payment['invoice_no']) ?></a></p>
                    <?php endif; ?>
                </section>
            </div>

            <dl class="receipt-amounts">
                <dt>Transaction type</dt><dd><?= View::e(ucfirst($payment['type'])) ?></dd>
                <dt>Payment method</dt><dd><?= View::e(strtoupper($payment['method'])) ?></dd>
                <dt>Transaction reference</dt><dd><?= View::e($payment['external_ref'] ?: '—') ?></dd>
                <dt>Recorded amount</dt><dd class="receipt-total">₱<?= View::e(number_format((float) $payment['amount'], 2)) ?></dd>
                <?php if ($payment['invoice_total_cents'] !== null): ?>
                    <dt>Invoice total</dt><dd><?= $money((int) $payment['invoice_total_cents']) ?></dd>
                    <dt>Current net payments</dt><dd><?= $money((int) $payment['net_paid_cents']) ?></dd>
                    <dt>Current outstanding balance</dt><dd><?= $money((int) $payment['outstanding_cents']) ?></dd>
                    <?php if ((int) $payment['credit_cents'] > 0): ?>
                        <dt>Credit from overpayment</dt><dd><?= $money((int) $payment['credit_cents']) ?></dd>
                    <?php endif; ?>
                <?php else: ?>
                    <dt>Invoice balance</dt><dd>Available after an invoice is issued</dd>
                <?php endif; ?>
            </dl>
            <p class="receipt-immutable-note">This receipt reflects an append-only payment record. Refunds are recorded separately and do not overwrite prior receipts.</p>
        </article>
    <?php endif; ?>
</section>
<?php
View::layout('Payment receipt', ob_get_clean());
