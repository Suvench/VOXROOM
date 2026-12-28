<?php

declare(strict_types=1);

$managerPermission = 'manager.bookings.view';
require_once __DIR__ . '/_bootstrap.php';

$filters = [
    'reference' => trim((string) ($_GET['reference'] ?? '')),
    'customer' => trim((string) ($_GET['customer'] ?? '')),
    'date' => trim((string) ($_GET['date'] ?? '')),
    'source' => trim((string) ($_GET['source'] ?? '')),
    'status' => trim((string) ($_GET['status'] ?? '')),
];
$sql = "
    SELECT b.id,b.reference,b.start_at,b.end_at,b.guest_count,b.source,b.status,
           b.quoted_rate,b.deposit_required,c.full_name AS customer_name,
           r.name AS room_name,r.code AS room_code
    FROM bookings b
    JOIN customers c ON c.id=b.customer_id
    JOIN rooms r ON r.id=b.room_id
    WHERE 1=1
";
$params = [];
if ($filters['reference'] !== '') {
    $sql .= " AND b.reference LIKE :reference";
    $params['reference'] = '%' . $filters['reference'] . '%';
}
if ($filters['customer'] !== '') {
    $sql .= " AND (c.full_name LIKE :name_search OR c.email LIKE :email_search OR c.phone LIKE :phone_search)";
    $pattern = '%' . $filters['customer'] . '%';
    $params['name_search'] = $pattern;
    $params['email_search'] = $pattern;
    $params['phone_search'] = $pattern;
}
if ($filters['date'] !== '') {
    $sql .= " AND DATE(b.start_at)=:booking_date";
    $params['booking_date'] = $filters['date'];
}
if (in_array($filters['source'], ['online','walk_in'], true)) {
    $sql .= " AND b.source=:source";
    $params['source'] = $filters['source'];
}
$statuses = ['pending','confirmed','checked_in','completed','rejected','cancelled','no_show'];
if (in_array($filters['status'], $statuses, true)) {
    $sql .= " AND b.status=:status";
    $params['status'] = $filters['status'];
}
$sql .= " ORDER BY b.start_at DESC,b.id DESC LIMIT 500";
$statement = $db->prepare($sql);
$statement->execute($params);
$bookings = $statement->fetchAll();

ob_start();
?>
<div class="manager-page-heading"><div><p class="eyebrow">Operations</p><h1>All bookings</h1></div><a class="secondary-button" href="history.php">Booking and transaction history</a></div>
<form class="manager-filter manager-filters-wide" method="get">
    <div class="field"><label>Reference</label><input name="reference" value="<?= View::e($filters['reference']) ?>"></div>
    <div class="field"><label>Customer</label><input name="customer" value="<?= View::e($filters['customer']) ?>"></div>
    <div class="field"><label>Date</label><input type="date" name="date" value="<?= View::e($filters['date']) ?>"></div>
    <div class="field"><label>Source</label><select name="source"><option value="">All</option><option value="online" <?= $filters['source']==='online'?'selected':'' ?>>Online</option><option value="walk_in" <?= $filters['source']==='walk_in'?'selected':'' ?>>Walk-in</option></select></div>
    <div class="field"><label>Status</label><select name="status"><option value="">All</option><?php foreach ($statuses as $status): ?><option value="<?= $status ?>" <?= $filters['status']===$status?'selected':'' ?>><?= View::e(ucwords(str_replace('_',' ',$status))) ?></option><?php endforeach; ?></select></div>
    <button class="secondary-button" type="submit">Filter</button>
</form>
<div class="manager-table-wrap"><table class="manager-table">
    <thead><tr><th>Reference</th><th>Customer</th><th>Room</th><th>Date</th><th>Start–end</th><th>Guests</th><th>Source</th><th>Status</th><th>Rate / deposit</th></tr></thead>
    <tbody><?php foreach ($bookings as $booking): $start=new DateTimeImmutable($booking['start_at']);$end=new DateTimeImmutable($booking['end_at']); ?>
        <tr><td><?= View::e($booking['reference']) ?></td><td><?= View::e($booking['customer_name']) ?></td><td><?= View::e($booking['room_name']) ?> <span>(<?= View::e($booking['room_code']) ?>)</span></td><td><?= View::e($start->format('M j, Y')) ?></td><td><?= View::e($start->format('g:i A')) ?>–<?= View::e($end->format('g:i A')) ?></td><td><?= (int) $booking['guest_count'] ?></td><td><?= View::e(str_replace('_',' ',ucfirst($booking['source']))) ?></td><td><?= View::e(ucwords(str_replace('_',' ',$booking['status']))) ?></td><td>₱<?= number_format((float) $booking['quoted_rate'],2) ?><br><span>Deposit ₱<?= number_format((float) $booking['deposit_required'],2) ?></span></td></tr>
    <?php endforeach; ?><?php if (!$bookings): ?><tr><td colspan="9" class="table-empty">No bookings found.</td></tr><?php endif; ?></tbody>
</table></div>
<?php
$pageTitle = 'All bookings';
$body = ob_get_clean();
require __DIR__ . '/_render.php';
