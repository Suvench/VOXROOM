<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../src/Support/View.php';
require_once __DIR__ . '/../../src/Support/Auth.php';
require_once __DIR__ . '/../../src/Models/InvoiceRepository.php';

Auth::requireStaff(databaseConnection());
$invoiceId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$invoiceId = $invoiceId !== false && $invoiceId !== null ? (int) $invoiceId : 0;
$repository = new InvoiceRepository(databaseConnection());
$invoice = $invoiceId > 0 ? $repository->invoice($invoiceId) : null;
$money = static fn (int $cents): string => '₱' . number_format($cents / 100, 2);

if (!$invoice) {
    http_response_code(404);
}

ob_start();
?>
<section class="staff-page invoice-detail-page">
    <div class="page-heading staff-heading invoice-actions">
        <div>
            <p class="eyebrow">Finalized invoice</p>
            <h1><?= $invoice ? View::e($invoice['invoice_no']) : 'Invoice not found' ?></h1>
        </div>
        <div class="staff-heading-actions">
            <a class="secondary-button" href="invoices.php">Back to invoices</a>
            <?php if ($invoice): ?>
                <a class="secondary-button" href="payment.php?booking_id=<?= (int) $invoice['booking_id'] ?>">Record payment</a>
                <button class="button" type="button" onclick="window.print()">Print invoice</button>
            <?php endif; ?>
        </div>
    </div>

    <?php if (isset($_GET['created']) && $_GET['created'] === '1' && $invoice): ?>
        <div class="notice invoice-actions" role="status">Invoice generated and finalized.</div>
    <?php endif; ?>

    <?php if (!$invoice): ?>
        <div class="empty-state">
            <h2>Invoice not found</h2>
            <p class="muted">The invoice may have been removed or the link is invalid.</p>
        </div>
    <?php else: ?>
        <?php
        $actualStart = $invoice['started_at'] ?: $invoice['checked_in_at'];
        $paymentRows = $invoice['payments'];
        ?>
        <article class="invoice-document">
            <header class="invoice-document-header">
                <div>
                    <p class="eyebrow">Room session invoice</p>
                    <h2><?= View::e(APP_NAME) ?></h2>
                </div>
                <dl>
                    <dt>Invoice number</dt><dd><?= View::e($invoice['invoice_no']) ?></dd>
                    <dt>Issued</dt><dd><?= View::e((new DateTimeImmutable($invoice['created_at']))->format('M j, Y g:i A')) ?></dd>
                    <dt>Status</dt><dd><?= View::e(ucfirst($invoice['current_status'])) ?></dd>
                </dl>
            </header>

            <div class="invoice-customer-grid">
                <section>
                    <h3>Customer</h3>
                    <p><strong><?= View::e($invoice['customer_name']) ?></strong></p>
                    <p><?= View::e($invoice['customer_email'] ?: '—') ?></p>
                    <p><?= View::e($invoice['customer_phone'] ?: '—') ?></p>
                </section>
                <section>
                    <h3>Booking and session</h3>
                    <p>Reference: <strong><?= View::e($invoice['reference']) ?></strong></p>
                    <p>Room: <?= View::e($invoice['room_name']) ?> (<?= View::e($invoice['room_code']) ?>)</p>
                    <p>Session:
                        <?php if ($actualStart && $invoice['ended_at']): ?>
                            <?= View::e((new DateTimeImmutable($actualStart))->format('M j, Y g:i:s A')) ?>
                            – <?= View::e((new DateTimeImmutable($invoice['ended_at']))->format('M j, Y g:i:s A')) ?>
                        <?php else: ?>
                            Session timestamps unavailable
                        <?php endif; ?>
                    </p>
                    <p>Scheduled end:
                        <?= $invoice['scheduled_end']
                            ? View::e((new DateTimeImmutable($invoice['scheduled_end']))->format('M j, Y g:i:s A'))
                            : '—' ?>
                    </p>
                    <p>Booking type: <?= View::e($invoice['package_name'] ?: 'Hourly') ?></p>
                </section>
            </div>

            <div class="booking-table-wrap">
                <table class="booking-table invoice-line-table">
                    <thead>
                        <tr><th>Item</th><th>Qty</th><th>Unit price</th><th>Amount</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($invoice['items'] as $item): ?>
                            <tr>
                                <td><?= View::e($item['description']) ?></td>
                                <td><?= View::e(number_format((float) $item['quantity'], 2)) ?></td>
                                <td>₱<?= View::e(number_format((float) $item['unit_price'], 2)) ?></td>
                                <td>₱<?= View::e(number_format((float) $item['amount'], 2)) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$invoice['items']): ?>
                            <tr><td colspan="4" class="table-empty">No billable line items.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <dl class="invoice-totals">
                <dt>Subtotal</dt><dd><?= $money((int) $invoice['subtotal_cents']) ?></dd>
                <dt>Discount</dt><dd><?= $money((int) $invoice['discount_cents']) ?></dd>
                <?php if ((int) $invoice['discount_cents'] > 0): ?>
                    <dt>Discount approved by</dt><dd><?= View::e($invoice['discount_approver'] ?: 'Manager') ?></dd>
                    <dt>Approval reason</dt><dd><?= View::e($invoice['discount_audit_details'] ?: 'See audit history') ?></dd>
                <?php endif; ?>
                <dt>Tax</dt><dd><?= $money((int) $invoice['tax_cents']) ?></dd>
                <dt class="invoice-total-label">Total</dt><dd class="invoice-total-value"><?= $money((int) $invoice['total_cents']) ?></dd>
                <dt>Net payments</dt><dd><?= $money((int) $invoice['net_paid_cents']) ?></dd>
                <dt>Outstanding balance</dt><dd><?= $money((int) $invoice['outstanding_cents']) ?></dd>
                <?php if ((int) $invoice['credit_cents'] > 0): ?>
                    <dt>Credit from overpayment</dt><dd><?= $money((int) $invoice['credit_cents']) ?></dd>
                <?php endif; ?>
            </dl>

            <section class="invoice-payment-history">
                <h3>Payment history</h3>
                <?php if (!$paymentRows): ?>
                    <p class="muted">No deposits, payments, or refunds are recorded for this booking.</p>
                <?php else: ?>
                    <div class="booking-table-wrap">
                        <table class="booking-table invoice-line-table">
                            <thead><tr><th>Receipt</th><th>Type</th><th>Method</th><th>Amount</th><th>Received by</th><th>Date</th></tr></thead>
                            <tbody>
                                <?php foreach ($paymentRows as $payment): ?>
                                    <tr>
                                        <td><?= View::e($payment['receipt_no']) ?></td>
                                        <td><?= View::e(ucfirst($payment['type'])) ?></td>
                                        <td><?= View::e(strtoupper($payment['method'])) ?></td>
                                        <td>₱<?= View::e(number_format((float) $payment['amount'], 2)) ?></td>
                                        <td><?= View::e($payment['receiver_name']) ?></td>
                                        <td><?= View::e((new DateTimeImmutable($payment['created_at']))->format('M j, Y g:i A')) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
            <p class="invoice-immutable-note">Finalized invoice. This document is read-only.</p>
        </article>
    <?php endif; ?>
</section>
<?php
View::layout('Invoice', ob_get_clean());
