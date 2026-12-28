<?php

declare(strict_types=1);

$managerPermission = 'manager.policies.manage';
require_once __DIR__ . '/_bootstrap.php';

$days = [0 => 'Sunday',1 => 'Monday',2 => 'Tuesday',3 => 'Wednesday',4 => 'Thursday',5 => 'Friday',6 => 'Saturday'];
$errors = [];
$flash = ManagerAccess::consumeFlash();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::verifyCsrf($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please reload and try again.';
    } else {
        $hours = is_array($_POST['hours'] ?? null) ? $_POST['hours'] : [];
        $validated = [];
        foreach ($days as $day => $name) {
            $row = $hours[$day] ?? [];
            $open = (string) ($row['open_time'] ?? '');
            $close = (string) ($row['close_time'] ?? '');
            $closed = isset($row['is_closed']) ? 1 : 0;
            if (!preg_match('/^\d{2}:\d{2}$/', $open) || !preg_match('/^\d{2}:\d{2}$/', $close)) {
                $errors[] = 'Enter valid opening and closing times for ' . $name . '.';
                continue;
            }
            if ((int) substr($open, 0, 2) > 23 || (int) substr($close, 0, 2) > 23 || (int) substr($open, 3, 2) > 59 || (int) substr($close, 3, 2) > 59) {
                $errors[] = 'Enter valid opening and closing times for ' . $name . '.';
                continue;
            }
            $validated[$day] = [$open . ':00', $close . ':00', $closed];
        }
        if (!$errors && count($validated) === 7) {
            $db->beginTransaction();
            try {
                $save = $db->prepare("
                    INSERT INTO operating_hours (day_of_week,open_time,close_time,is_closed)
                    VALUES (:day,:open_time,:close_time,:is_closed)
                    ON DUPLICATE KEY UPDATE
                        open_time=VALUES(open_time),close_time=VALUES(close_time),is_closed=VALUES(is_closed)
                ");
                foreach ($validated as $day => [$open, $close, $closed]) {
                    $save->execute(['day' => $day, 'open_time' => $open, 'close_time' => $close, 'is_closed' => $closed]);
                }
                ManagerAccess::recordAudit($db, (int) $_SESSION['user']['id'], 'operating_hours_updated', 'operating_hours', null, 'Updated weekly operating hours');
                $db->commit();
                ManagerAccess::setFlash('success', 'Operating hours saved.');
                header('Location: hours.php');
                exit;
            } catch (Throwable $exception) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                $errors[] = 'Unable to save operating hours.';
            }
        }
    }
}

$stored = $db->query("SELECT day_of_week,open_time,close_time,is_closed FROM operating_hours")->fetchAll(PDO::FETCH_GROUP | PDO::FETCH_UNIQUE);
$csrf = Auth::csrfToken();

ob_start();
?>
<div class="manager-page-heading"><div><p class="eyebrow">Business configuration</p><h1>Operating hours</h1></div><a class="secondary-button" href="policies.php">Booking policies</a></div>
<?php if ($flash): ?><div class="manager-alert <?= View::e($flash['type']) ?>"><?= View::e($flash['message']) ?></div><?php endif; ?>
<?php if ($errors): ?><div class="manager-alert error"><ul><?php foreach ($errors as $error): ?><li><?= View::e($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<form method="post" class="manager-panel manager-hours-form">
    <input type="hidden" name="csrf_token" value="<?= View::e($csrf) ?>">
    <?php foreach ($days as $day => $name): ?>
        <?php $row = $stored[$day] ?? ['open_time' => '10:00:00','close_time' => '02:00:00','is_closed' => 0]; ?>
        <div class="hours-row">
            <strong><?= View::e($name) ?></strong>
            <label>Open <input type="time" name="hours[<?= $day ?>][open_time]" value="<?= View::e(substr($row['open_time'],0,5)) ?>" required></label>
            <label>Close <input type="time" name="hours[<?= $day ?>][close_time]" value="<?= View::e(substr($row['close_time'],0,5)) ?>" required></label>
            <label><input type="checkbox" name="hours[<?= $day ?>][is_closed]" value="1" <?= (int) $row['is_closed'] ? 'checked' : '' ?>> Closed</label>
        </div>
    <?php endforeach; ?>
    <button class="button" type="submit">Save weekly hours</button>
</form>
<?php
$pageTitle = 'Operating hours';
$body = ob_get_clean();
require __DIR__ . '/_render.php';
