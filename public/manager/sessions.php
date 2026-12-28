<?php

declare(strict_types=1);

$managerPermission = 'manager.sessions.view';
require_once __DIR__ . '/_bootstrap.php';

$roomFilter = filter_input(INPUT_GET, 'room_id', FILTER_VALIDATE_INT);
$statusFilter = trim((string) ($_GET['status'] ?? ''));
$rooms = $db->query("SELECT id,name,code FROM rooms ORDER BY name")->fetchAll();

$sql = "
    SELECT rs.*,r.name AS room_name,r.code AS room_code,b.reference,
           c.full_name AS customer_name,started.full_name AS started_by_name,
           ended.full_name AS ended_by_name
    FROM room_sessions rs
    JOIN rooms r ON r.id=rs.room_id
    JOIN bookings b ON b.id=rs.booking_id
    JOIN customers c ON c.id=b.customer_id
    LEFT JOIN users started ON started.id=rs.started_by
    LEFT JOIN users ended ON ended.id=rs.ended_by
    WHERE 1=1
";
$params = [];
if ($roomFilter !== false && $roomFilter !== null && $roomFilter > 0) {
    $sql .= " AND rs.room_id=:room_id";
    $params['room_id'] = (int) $roomFilter;
}
if ($statusFilter === 'active') {
    $sql .= " AND rs.ended_at IS NULL";
} elseif ($statusFilter === 'ended') {
    $sql .= " AND rs.ended_at IS NOT NULL";
}
$sql .= " ORDER BY rs.checked_in_at DESC LIMIT 300";
$sessionsQuery = $db->prepare($sql);
$sessionsQuery->execute($params);
$sessions = $sessionsQuery->fetchAll();

$maintenance = $db->query("
    SELECT m.*,r.name AS room_name,r.code AS room_code,u.full_name AS reported_name
    FROM maintenance m JOIN rooms r ON r.id=m.room_id
    JOIN users u ON u.id=m.reported_by
    ORDER BY m.start_at DESC LIMIT 200
")->fetchAll();
$cleaning = $db->query("
    SELECT cl.*,r.name AS room_name,r.code AS room_code,u.full_name AS finished_name
    FROM cleaning_logs cl JOIN rooms r ON r.id=cl.room_id
    LEFT JOIN users u ON u.id=cl.finished_by
    ORDER BY cl.started_at DESC LIMIT 200
")->fetchAll();
$roomState = $db->query("
    SELECT r.id,r.code,r.name,r.status,r.is_active,f.name AS floor_name
    FROM rooms r JOIN floors f ON f.id=r.floor_id ORDER BY r.name
")->fetchAll();

ob_start();
?>
<div class="manager-page-heading"><div><p class="eyebrow">Operations</p><h1>Sessions & room conditions</h1></div></div>
<section class="manager-panel"><h2>Room status</h2><div class="manager-room-status"><?php foreach ($roomState as $room): ?><div><strong><?= View::e($room['name']) ?></strong><span><?= View::e($room['code']) ?> · <?= View::e($room['floor_name']) ?></span><span class="room-condition"><?= View::e(ucfirst($room['status'])) ?><?= !(int) $room['is_active'] ? ' · Inactive' : '' ?></span></div><?php endforeach; ?></div></section>
<section class="manager-panel">
    <h2>Room sessions</h2>
    <form class="manager-filter" method="get">
        <div class="field"><label>Room</label><select name="room_id"><option value="">All rooms</option><?php foreach ($rooms as $room): ?><option value="<?= (int) $room['id'] ?>" <?= (int) $roomFilter===(int) $room['id']?'selected':'' ?>><?= View::e($room['name']) ?> (<?= View::e($room['code']) ?>)</option><?php endforeach; ?></select></div>
        <div class="field"><label>Session status</label><select name="status"><option value="">All</option><option value="active" <?= $statusFilter==='active'?'selected':'' ?>>Active</option><option value="ended" <?= $statusFilter==='ended'?'selected':'' ?>>Ended</option></select></div>
        <button class="secondary-button" type="submit">Filter sessions</button>
    </form>
    <div class="manager-table-wrap"><table class="manager-table">
        <thead><tr><th>Room</th><th>Booking</th><th>Customer</th><th>Checked in</th><th>Started</th><th>Scheduled end</th><th>Ended</th><th>Status</th></tr></thead>
        <tbody><?php foreach ($sessions as $session): ?><tr><td><?= View::e($session['room_name']) ?> (<?= View::e($session['room_code']) ?>)</td><td><?= View::e($session['reference']) ?></td><td><?= View::e($session['customer_name']) ?></td><td><?= View::e($session['checked_in_at']) ?></td><td><?= View::e($session['started_at'] ?: '—') ?></td><td><?= View::e($session['scheduled_end'] ?: '—') ?></td><td><?= View::e($session['ended_at'] ?: '—') ?></td><td><?= $session['ended_at'] ? 'Ended' : 'Active' ?></td></tr><?php endforeach; ?><?php if (!$sessions): ?><tr><td colspan="8" class="table-empty">No room sessions found.</td></tr><?php endif; ?></tbody>
    </table></div>
</section>
<section class="manager-panel"><h2>Maintenance</h2><div class="manager-table-wrap"><table class="manager-table"><thead><tr><th>Room</th><th>Issue</th><th>Start–end</th><th>Status</th><th>Reported by</th></tr></thead><tbody><?php foreach ($maintenance as $item): ?><tr><td><?= View::e($item['room_name']) ?></td><td><?= View::e($item['issue']) ?></td><td><?= View::e($item['start_at']) ?> – <?= View::e($item['end_at'] ?: 'Open') ?></td><td><?= View::e(ucfirst($item['status'])) ?></td><td><?= View::e($item['reported_name']) ?></td></tr><?php endforeach; ?><?php if (!$maintenance): ?><tr><td colspan="5" class="table-empty">No maintenance records.</td></tr><?php endif; ?></tbody></table></div></section>
<section class="manager-panel"><h2>Cleaning logs</h2><div class="manager-table-wrap"><table class="manager-table"><thead><tr><th>Room</th><th>Started</th><th>Finished</th><th>Finished by</th></tr></thead><tbody><?php foreach ($cleaning as $item): ?><tr><td><?= View::e($item['room_name']) ?></td><td><?= View::e($item['started_at']) ?></td><td><?= View::e($item['finished_at'] ?: 'In progress') ?></td><td><?= View::e($item['finished_name'] ?: '—') ?></td></tr><?php endforeach; ?><?php if (!$cleaning): ?><tr><td colspan="4" class="table-empty">No cleaning logs.</td></tr><?php endif; ?></tbody></table></div></section>
<?php
$pageTitle = 'Sessions & room conditions';
$body = ob_get_clean();
require __DIR__ . '/_render.php';
