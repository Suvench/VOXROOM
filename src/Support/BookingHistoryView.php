<?php

declare(strict_types=1);

final class BookingHistoryView
{
    public static function content(
        string $title,
        string $baseUrl,
        array $filters,
        array $result,
        ?array $detail,
        bool $manager = false,
        bool $detailRequested = false
    ): string {
        $headingClass = $manager ? 'manager-page-heading' : 'page-heading';
        $filterClass = $manager ? 'manager-filter manager-filters-wide' : 'staff-filters';
        $tableWrapClass = $manager ? 'manager-table-wrap' : 'booking-table-wrap';
        $tableClass = $manager ? 'manager-table' : 'booking-table staff-booking-table';
        $statuses = ['pending', 'confirmed', 'checked_in', 'completed', 'rejected', 'cancelled', 'no_show'];

        ob_start();
        ?>
<section class="booking-history-page">
    <div class="<?= $headingClass ?>"><div><p class="eyebrow">Read-only records</p><h1><?= View::e($title) ?></h1></div></div>
    <?php if ($filters['errors']): ?>
        <div class="<?= $manager ? 'manager-alert error' : 'notice error' ?>" role="alert">
            <ul><?php foreach ($filters['errors'] as $error): ?><li><?= View::e($error) ?></li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>
    <form class="<?= $filterClass ?>" method="get" action="<?= View::e($baseUrl) ?>">
        <div class="field"><label for="history_from">From</label><input id="history_from" name="from" type="date" value="<?= View::e($filters['from_value']) ?>"></div>
        <div class="field"><label for="history_to">To</label><input id="history_to" name="to" type="date" value="<?= View::e($filters['to_value']) ?>"></div>
        <div class="field"><label for="history_search">Search</label><input id="history_search" name="q" value="<?= View::e($filters['search']) ?>" placeholder="Reference, customer, room"></div>
        <div class="field"><label for="history_status">Final status</label><select id="history_status" name="status"><option value="">All statuses</option>
            <?php foreach ($statuses as $status): ?><option value="<?= View::e($status) ?>" <?= $filters['status'] === $status ? 'selected' : '' ?>><?= View::e(ucwords(str_replace('_', ' ', $status))) ?></option><?php endforeach; ?>
        </select></div>
        <button class="<?= $manager ? 'secondary-button' : 'button' ?>" type="submit">Filter history</button>
        <a class="text-link" href="<?= View::e($baseUrl) ?>">Clear filters</a>
    </form>

    <section class="manager-panel">
        <h2>Bookings <span class="muted">(<?= number_format((int) $result['total']) ?> records)</span></h2>
        <div class="<?= $tableWrapClass ?>">
            <table class="<?= $tableClass ?>">
                <thead><tr><th>Reference</th><th>Customer</th><th>Room</th><th>Schedule</th><th>Source</th><th>Final status</th><th></th></tr></thead>
                <tbody>
                    <?php foreach ($result['rows'] as $booking): ?>
                        <?php $start = new DateTimeImmutable($booking['start_at']); $end = new DateTimeImmutable($booking['end_at']); ?>
                        <tr>
                            <td><strong><?= View::e($booking['reference']) ?></strong></td>
                            <td><?= View::e($booking['customer_name']) ?></td>
                            <td><?= View::e($booking['room_name']) ?> <span>(<?= View::e($booking['room_code']) ?>)</span></td>
                            <td><?= View::e($start->format('M j, Y')) ?><br><span><?= View::e($start->format('g:i A')) ?>–<?= View::e($end->format('g:i A')) ?></span></td>
                            <td><?= View::e(str_replace('_', ' ', ucfirst($booking['source']))) ?></td>
                            <td><span class="booking-status status-<?= View::e($booking['status']) ?>"><?= View::e(ucwords(str_replace('_', ' ', $booking['status']))) ?></span></td>
                            <td><a class="text-link" href="<?= View::e(self::url($baseUrl, $filters, $result['page'], (int) $booking['id'])) ?>">Details</a></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$result['rows']): ?><tr><td colspan="7" class="table-empty">No booking records match these filters.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
        <p class="result-note">Page <?= (int) $result['page'] ?> of <?= (int) $result['total_pages'] ?> · <?= (int) $result['page_size'] ?> records per page</p>
        <?php if ($result['total_pages'] > 1): ?>
            <nav class="history-pagination" aria-label="Booking history pages">
                <?php if ($result['page'] > 1): ?><a class="secondary-button" href="<?= View::e(self::url($baseUrl, $filters, $result['page'] - 1)) ?>">Previous</a><?php endif; ?>
                <span>Page <?= (int) $result['page'] ?> of <?= (int) $result['total_pages'] ?></span>
                <?php if ($result['page'] < $result['total_pages']): ?><a class="secondary-button" href="<?= View::e(self::url($baseUrl, $filters, $result['page'] + 1)) ?>">Next</a><?php endif; ?>
            </nav>
        <?php endif; ?>
    </section>

    <?php if ($detailRequested && $detail === null): ?>
        <div class="<?= $manager ? 'manager-alert error' : 'notice error' ?>" role="alert">Booking history record not found or unavailable.</div>
    <?php elseif ($detail !== null): ?>
        <?= self::detail($detail, $baseUrl, $filters, $result['page'], $manager) ?>
    <?php endif; ?>
</section>
        <?php
        return (string) ob_get_clean();
    }

    private static function detail(array $booking, string $baseUrl, array $filters, int $page, bool $manager): string
    {
        ob_start();
        ?>
<section class="manager-panel booking-history-detail" id="booking-details">
    <div class="page-heading staff-heading">
        <div><p class="eyebrow">Historical record</p><h2><?= View::e($booking['reference']) ?></h2></div>
        <a class="text-link" href="<?= View::e(self::url($baseUrl, $filters, $page)) ?>">Close details</a>
    </div>
    <dl class="reservation-summary-list">
        <dt>Customer</dt><dd><?= View::e($booking['customer_name']) ?> · <?= View::e($booking['customer_email'] ?: 'No email') ?> · <?= View::e($booking['customer_phone'] ?: 'No phone') ?></dd>
        <dt>Room</dt><dd><?= View::e($booking['room_name']) ?> (<?= View::e($booking['room_code']) ?>) · <?= View::e($booking['category_name']) ?></dd>
        <dt>Package</dt><dd><?= View::e($booking['package_name'] ?: 'Hourly booking') ?></dd>
        <dt>Schedule</dt><dd><?= View::e((new DateTimeImmutable($booking['start_at']))->format('M j, Y g:i A')) ?>–<?= View::e((new DateTimeImmutable($booking['end_at']))->format('g:i A')) ?></dd>
        <dt>Guests</dt><dd><?= (int) $booking['guest_count'] ?></dd>
        <dt>Source</dt><dd><?= View::e(str_replace('_', ' ', ucfirst($booking['source']))) ?></dd>
        <dt>Final status</dt><dd><span class="booking-status status-<?= View::e($booking['status']) ?>"><?= View::e(ucwords(str_replace('_', ' ', $booking['status']))) ?></span></dd>
        <dt>Quoted rate</dt><dd>₱<?= number_format((float) $booking['quoted_rate'], 2) ?></dd>
        <dt>Required deposit</dt><dd>₱<?= number_format((float) $booking['deposit_required'], 2) ?></dd>
    </dl>

    <div class="booking-history-detail-grid">
        <section>
            <h3>Status history</h3>
            <?php if (!$booking['status_history']): ?><p class="muted">No status changes recorded.</p>
            <?php else: ?><ul class="history-list">
                <?php foreach ($booking['status_history'] as $item): ?>
                    <li><strong><?= View::e(ucwords(str_replace('_', ' ', $item['status']))) ?></strong>
                        <span><?= View::e((new DateTimeImmutable($item['created_at']))->format('M j, Y g:i A')) ?></span>
                        <?php if ($item['reason']): ?><p><?= View::e($item['reason']) ?></p><?php endif; ?>
                        <small><?= View::e($item['changed_by_name'] ?: 'System') ?></small>
                    </li>
                <?php endforeach; ?>
            </ul><?php endif; ?>
        </section>
        <section>
            <h3>Change requests</h3>
            <?php if (!$booking['change_requests']): ?><p class="muted">No booking change requests recorded.</p>
            <?php else: ?><ul class="history-list">
                <?php foreach ($booking['change_requests'] as $request): ?>
                    <li><strong><?= View::e(ucfirst($request['status'])) ?></strong>
                        <span><?= View::e((new DateTimeImmutable($request['created_at']))->format('M j, Y g:i A')) ?></span>
                        <p><?= View::e($request['details']) ?></p>
                        <?php if ($request['handled_by_name']): ?><small>Handled by <?= View::e($request['handled_by_name']) ?></small><?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul><?php endif; ?>
        </section>
    </div>

    <section>
        <h3>Invoices</h3>
        <?php if (!$booking['invoices']): ?><p class="muted">No invoice recorded.</p>
        <?php else: ?>
            <?php foreach ($booking['invoices'] as $invoice): ?>
                <article class="booking-history-invoice">
                    <p><strong><?= View::e($invoice['invoice_no']) ?></strong> · <?= View::e(ucfirst($invoice['status'])) ?> · <?= View::e((new DateTimeImmutable($invoice['created_at']))->format('M j, Y g:i A')) ?></p>
                    <div class="booking-table-wrap"><table class="<?= $manager ? 'manager-table' : 'booking-table' ?>">
                        <thead><tr><th>Item</th><th>Quantity</th><th>Unit price</th><th>Amount</th></tr></thead>
                        <tbody><?php foreach ($invoice['items'] as $item): ?>
                            <tr><td><?= View::e($item['description']) ?> <span>(<?= View::e($item['type']) ?>)</span></td><td><?= View::e($item['quantity']) ?></td><td>₱<?= number_format((float) $item['unit_price'], 2) ?></td><td>₱<?= number_format((float) $item['amount'], 2) ?></td></tr>
                        <?php endforeach; ?></tbody>
                    </table></div>
                    <p class="result-note">Subtotal ₱<?= number_format((float) $invoice['subtotal'], 2) ?> · Discount ₱<?= number_format((float) $invoice['discount'], 2) ?> · Tax ₱<?= number_format((float) $invoice['tax'], 2) ?> · Total ₱<?= number_format((float) $invoice['total'], 2) ?></p>
                </article>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>

    <section>
        <h3>Payments and refunds</h3>
        <?php if (!$booking['payments']): ?><p class="muted">No payment or refund transactions recorded.</p>
        <?php else: ?>
            <div class="booking-table-wrap"><table class="<?= $manager ? 'manager-table' : 'booking-table' ?>">
                <thead><tr><th>Receipt</th><th>Type</th><th>Method</th><th>Amount</th><th>Transaction reference</th><th>Received by</th><th>Date</th></tr></thead>
                <tbody><?php foreach ($booking['payments'] as $payment): ?>
                    <tr><td><?= View::e($payment['receipt_no']) ?></td><td><?= View::e(ucfirst($payment['type'])) ?></td><td><?= View::e(strtoupper($payment['method'])) ?></td><td>₱<?= number_format((float) $payment['amount'], 2) ?></td><td><?= View::e($payment['external_ref'] ?: '—') ?></td><td><?= View::e($payment['received_by_name']) ?></td><td><?= View::e((new DateTimeImmutable($payment['created_at']))->format('M j, Y g:i A')) ?></td></tr>
                <?php endforeach; ?></tbody>
            </table></div>
        <?php endif; ?>
    </section>
</section>
        <?php
        return (string) ob_get_clean();
    }

    private static function url(string $baseUrl, array $filters, int $page, ?int $bookingId = null): string
    {
        $query = [
            'from' => $filters['from_value'],
            'to' => $filters['to_value'],
            'q' => $filters['search'],
            'status' => $filters['status'],
            'page' => $page,
        ];
        if ($bookingId !== null) {
            $query['id'] = $bookingId;
        }

        return $baseUrl . '?' . http_build_query($query);
    }
}
