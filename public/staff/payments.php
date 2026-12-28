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
$filters = [
    'reference' => trim((string) ($_GET['reference'] ?? '')),
    'customer' => trim((string) ($_GET['customer'] ?? '')),
    'type' => trim((string) ($_GET['type'] ?? '')),
    'method' => trim((string) ($_GET['method'] ?? '')),
];
$bookings = $repository->searchBookings($filters);
$payments = $repository->history($filters);
$money = static fn (int $cents): string => '₱' . number_format($cents / 100, 2);

ob_start();
?>
<section class="staff-page payment-management-page">
    <div class="page-heading staff-heading">
        <div>
            <p class="eyebrow">Internal operations</p>
            <h1>Payments</h1>
            <p class="muted">Staff-recorded payments, deposits, and authorized refunds. Amounts are reflected from the payment ledger.</p>
        </div>
    </div>

    <section class="payment-panel">
        <h2>Bookings</h2>
        <form class="staff-filters payment-filters" method="get">
            <div class="field">
                <label for="reference">Booking reference</label>
                <input id="reference" name="reference" value="<?= View::e($filters['reference']) ?>">
            </div>
            <div class="field">
                <label for="customer">Customer</label>
                <input id="customer" name="customer" value="<?= View::e($filters['customer']) ?>">
            </div>
            <button class="button" type="submit">Search bookings</button>
        </form>

        <div class="booking-table-wrap">
            <table class="booking-table staff-booking-table payment-table">
                <thead>
                    <tr>
                        <th>Booking</th>
                        <th>Customer</th>
                        <th>Room</th>
                        <th>Booking status</th>
                        <th>Invoice</th>
                        <th>Net payments</th>
                        <th>Outstanding / credit</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($bookings as $booking): ?>
                        <tr>
                            <td><strong><?= View::e($booking['reference']) ?></strong></td>
                            <td><?= View::e($booking['customer_name']) ?></td>
                            <td><?= View::e($booking['room_name']) ?> <span>(<?= View::e($booking['room_code']) ?>)</span></td>
                            <td><?= View::e(ucwords(str_replace('_', ' ', $booking['booking_status']))) ?></td>
                            <td>
                                <?php if ($booking['invoice_id'] !== null): ?>
                                    <a href="invoice.php?id=<?= (int) $booking['invoice_id'] ?>"><?= View::e($booking['invoice_no']) ?></a>
                                <?php else: ?>
                                    No invoice yet
                                <?php endif; ?>
                            </td>
                            <td><?= $money((int) $booking['net_paid_cents']) ?></td>
                            <td>
                                <?php if ($booking['outstanding_cents'] !== null): ?>
                                    <?= $money((int) $booking['outstanding_cents']) ?> outstanding
                                    <?php if ((int) $booking['credit_cents'] > 0): ?>
                                        <br><span><?= $money((int) $booking['credit_cents']) ?> credit</span>
                                    <?php endif; ?>
                                <?php else: ?>
                                    Awaiting invoice
                                <?php endif; ?>
                            </td>
                            <td><a class="secondary-button" href="payment.php?booking_id=<?= (int) $booking['booking_id'] ?>">Record payment</a></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$bookings): ?>
                        <tr><td colspan="8" class="table-empty">No matching bookings.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="payment-panel">
        <h2>Payment history</h2>
        <form class="staff-filters payment-filters" method="get">
            <div class="field">
                <label for="history_reference">Booking reference</label>
                <input id="history_reference" name="reference" value="<?= View::e($filters['reference']) ?>">
            </div>
            <div class="field">
                <label for="history_customer">Customer</label>
                <input id="history_customer" name="customer" value="<?= View::e($filters['customer']) ?>">
            </div>
            <div class="field">
                <label for="type">Type</label>
                <select id="type" name="type">
                    <option value="">All types</option>
                    <?php foreach (['deposit', 'payment', 'refund'] as $type): ?>
                        <option value="<?= $type ?>" <?= $filters['type'] === $type ? 'selected' : '' ?>><?= View::e(ucfirst($type)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="method">Method</label>
                <select id="method" name="method">
                    <option value="">All methods</option>
                    <?php foreach (['cash', 'gcash', 'card', 'bank'] as $method): ?>
                        <option value="<?= $method ?>" <?= $filters['method'] === $method ? 'selected' : '' ?>><?= View::e(strtoupper($method)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button class="button" type="submit">Filter history</button>
        </form>

        <div class="booking-table-wrap">
            <table class="booking-table staff-booking-table payment-table">
                <thead>
                    <tr>
                        <th>Receipt</th>
                        <th>Booking</th>
                        <th>Customer</th>
                        <th>Type</th>
                        <th>Method</th>
                        <th>Amount</th>
                        <th>Transaction reference</th>
                        <th>Received by</th>
                        <th>Date</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($payments as $payment): ?>
                        <tr>
                            <td><a href="receipt.php?id=<?= (int) $payment['id'] ?>"><?= View::e($payment['receipt_no']) ?></a></td>
                            <td><?= View::e($payment['reference']) ?></td>
                            <td><?= View::e($payment['customer_name']) ?></td>
                            <td><?= View::e(ucfirst($payment['type'])) ?></td>
                            <td><?= View::e(strtoupper($payment['method'])) ?></td>
                            <td>₱<?= View::e(number_format((float) $payment['amount'], 2)) ?></td>
                            <td><?= View::e($payment['external_ref'] ?: '—') ?></td>
                            <td><?= View::e($payment['received_by_name']) ?></td>
                            <td><?= View::e((new DateTimeImmutable($payment['created_at']))->format('M j, Y g:i A')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$payments): ?>
                        <tr><td colspan="9" class="table-empty">No matching payment records.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</section>
<?php
View::layout('Payments', ob_get_clean());
