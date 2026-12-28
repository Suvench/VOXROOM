<?php

declare(strict_types=1);

$managerPermission = 'manager.billing.view';
require_once __DIR__ . '/_bootstrap.php';

$invoiceStatus = trim((string) ($_GET['invoice_status'] ?? ''));
$paymentMethod = trim((string) ($_GET['method'] ?? ''));
$invoiceSql = "
    SELECT invoice_rows.*
    FROM (
        SELECT payment_summary.*,
               GREATEST(payment_summary.total - payment_summary.net_paid, 0.00) AS outstanding_balance,
               GREATEST(payment_summary.net_paid - payment_summary.total, 0.00) AS credit_balance,
               CASE
                   WHEN payment_summary.status = 'void' THEN 'void'
                   WHEN payment_summary.net_paid >= payment_summary.total THEN 'paid'
                   WHEN payment_summary.net_paid > 0 THEN 'partial'
                   ELSE 'unpaid'
               END AS current_status
        FROM (
            SELECT i.*,b.reference,c.full_name AS customer_name,
                   COALESCE(payment_totals.collected_total,0.00)
                       - COALESCE(payment_totals.refunded_total,0.00) AS net_paid
            FROM invoices i
            JOIN bookings b ON b.id=i.booking_id
            JOIN customers c ON c.id=b.customer_id
            LEFT JOIN (
                SELECT booking_id,
                       SUM(CASE WHEN type='refund' THEN 0.00 ELSE amount END) AS collected_total,
                       SUM(CASE WHEN type='refund' THEN amount ELSE 0.00 END) AS refunded_total
                FROM payments
                GROUP BY booking_id
            ) payment_totals ON payment_totals.booking_id=b.id
        ) payment_summary
    ) invoice_rows
    WHERE 1=1
";
$invoiceParams = [];
if (in_array($invoiceStatus, ['unpaid','partial','paid','void'], true)) {
    $invoiceSql .= " AND invoice_rows.current_status=:status";
    $invoiceParams['status'] = $invoiceStatus;
}
$invoiceSql .= " ORDER BY invoice_rows.created_at DESC, invoice_rows.id DESC LIMIT 300";
$invoiceQuery = $db->prepare($invoiceSql);
$invoiceQuery->execute($invoiceParams);
$invoices = $invoiceQuery->fetchAll();

$paymentSql = "
    SELECT p.*,b.reference,c.full_name AS customer_name,u.full_name AS receiver_name
    FROM payments p JOIN bookings b ON b.id=p.booking_id
    JOIN customers c ON c.id=b.customer_id
    JOIN users u ON u.id=p.received_by WHERE 1=1
";
$paymentParams = [];
if (in_array($paymentMethod, ['cash','gcash','card','bank'], true)) {
    $paymentSql .= " AND p.method=:method";
    $paymentParams['method'] = $paymentMethod;
}
$paymentSql .= " ORDER BY p.created_at DESC LIMIT 300";
$paymentQuery = $db->prepare($paymentSql);
$paymentQuery->execute($paymentParams);
$payments = $paymentQuery->fetchAll();

ob_start();
?>
<div class="manager-page-heading">
    <div><p class="eyebrow">Finance records</p><h1>Payments & invoices</h1></div>
    <div class="manager-heading-actions">
        <a class="secondary-button" href="../staff/payments.php">Manage payments</a>
        <a class="button" href="../staff/invoices.php">Manage invoices</a>
    </div>
</div>
<section class="manager-panel">
    <h2>Invoices</h2>
    <form class="manager-filter" method="get"><div class="field"><label>Invoice status</label><select name="invoice_status"><option value="">All</option><?php foreach (['unpaid','partial','paid','void'] as $status): ?><option value="<?= $status ?>" <?= $invoiceStatus===$status?'selected':'' ?>><?= View::e(ucfirst($status)) ?></option><?php endforeach; ?></select></div><button class="secondary-button" type="submit">Filter invoices</button></form>
    <div class="manager-table-wrap"><table class="manager-table"><thead><tr><th>Invoice</th><th>Booking</th><th>Customer</th><th>Subtotal</th><th>Discount</th><th>Tax</th><th>Total</th><th>Net paid</th><th>Balance / credit</th><th>Status</th><th>Created</th></tr></thead><tbody><?php foreach ($invoices as $invoice): ?><tr><td><a href="../staff/invoice.php?id=<?= (int) $invoice['id'] ?>"><?= View::e($invoice['invoice_no']) ?></a></td><td><?= View::e($invoice['reference']) ?></td><td><?= View::e($invoice['customer_name']) ?></td><td>₱<?= number_format((float) $invoice['subtotal'],2) ?></td><td>₱<?= number_format((float) $invoice['discount'],2) ?></td><td>₱<?= number_format((float) $invoice['tax'],2) ?></td><td>₱<?= number_format((float) $invoice['total'],2) ?></td><td>₱<?= number_format((float) $invoice['net_paid'],2) ?></td><td><?php if ((float) $invoice['credit_balance'] > 0): ?>₱<?= number_format((float) $invoice['credit_balance'],2) ?> credit<?php else: ?>₱<?= number_format((float) $invoice['outstanding_balance'],2) ?> due<?php endif; ?></td><td><?= View::e(ucfirst($invoice['current_status'])) ?></td><td><?= View::e($invoice['created_at']) ?></td></tr><?php endforeach; ?><?php if (!$invoices): ?><tr><td colspan="11" class="table-empty">No invoices found.</td></tr><?php endif; ?></tbody></table></div>
</section>
<section class="manager-panel">
    <h2>Payments</h2>
    <form class="manager-filter" method="get"><div class="field"><label>Payment method</label><select name="method"><option value="">All</option><?php foreach (['cash','gcash','card','bank'] as $method): ?><option value="<?= $method ?>" <?= $paymentMethod===$method?'selected':'' ?>><?= View::e(strtoupper($method)) ?></option><?php endforeach; ?></select></div><button class="secondary-button" type="submit">Filter payments</button></form>
    <div class="manager-table-wrap"><table class="manager-table"><thead><tr><th>Receipt</th><th>Booking</th><th>Customer</th><th>Type</th><th>Method</th><th>Amount</th><th>External ref</th><th>Received by</th><th>Created</th></tr></thead><tbody><?php foreach ($payments as $payment): ?><tr><td><a href="../staff/receipt.php?id=<?= (int) $payment['id'] ?>"><?= View::e($payment['receipt_no']) ?></a></td><td><?= View::e($payment['reference']) ?></td><td><?= View::e($payment['customer_name']) ?></td><td><?= View::e(ucfirst($payment['type'])) ?></td><td><?= View::e(strtoupper($payment['method'])) ?></td><td>₱<?= number_format((float) $payment['amount'],2) ?></td><td><?= View::e($payment['external_ref'] ?: '—') ?></td><td><?= View::e($payment['receiver_name']) ?></td><td><?= View::e($payment['created_at']) ?></td></tr><?php endforeach; ?><?php if (!$payments): ?><tr><td colspan="9" class="table-empty">No payments found.</td></tr><?php endif; ?></tbody></table></div>
</section>
<?php
$pageTitle = 'Payments & invoices';
$body = ob_get_clean();
require __DIR__ . '/_render.php';
