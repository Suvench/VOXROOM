<?php

declare(strict_types=1);

$managerPermission = 'manager.rooms.manage';
require_once __DIR__ . '/_bootstrap.php';

$errors = [];
$flash = ManagerAccess::consumeFlash();
$categories = $db->query("SELECT id,name FROM room_categories ORDER BY name")->fetchAll();
$floors = $db->query("SELECT id,name FROM floors ORDER BY name")->fetchAll();
$amenities = $db->query("SELECT id,name FROM amenities ORDER BY name")->fetchAll();
$editId = filter_input(INPUT_GET, 'edit', FILTER_VALIDATE_INT);
$editId = $editId !== false && $editId !== null ? (int) $editId : 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::verifyCsrf($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please reload and try again.';
    } else {
        $id = filter_var($_POST['room_id'] ?? null, FILTER_VALIDATE_INT);
        $code = trim((string) ($_POST['code'] ?? ''));
        $name = trim((string) ($_POST['name'] ?? ''));
        $categoryId = filter_var($_POST['category_id'] ?? null, FILTER_VALIDATE_INT);
        $floorId = filter_var($_POST['floor_id'] ?? null, FILTER_VALIDATE_INT);
        $capacity = filter_var($_POST['capacity'] ?? null, FILTER_VALIDATE_INT);
        $hourlyRate = filter_var($_POST['hourly_rate'] ?? null, FILTER_VALIDATE_FLOAT);
        $extensionRate = filter_var($_POST['extension_rate'] ?? null, FILTER_VALIDATE_FLOAT);
        $status = trim((string) ($_POST['status'] ?? 'available'));
        $active = isset($_POST['is_active']) ? 1 : 0;
        $description = trim((string) ($_POST['description'] ?? ''));
        $selectedAmenities = array_map('intval', is_array($_POST['amenities'] ?? null) ? $_POST['amenities'] : []);

        try {
            if (
                $code === '' || mb_strlen($code) > 20 || $name === '' || mb_strlen($name) > 80
                || $categoryId === false || $floorId === false || $capacity === false || $capacity < 1
                || $hourlyRate === false || $hourlyRate < 0 || $extensionRate === false || $extensionRate < 0
                || !in_array($status, ['available', 'occupied', 'cleaning', 'maintenance'], true)
            ) {
                throw new DomainException('Enter valid room details, rates, capacity, and status.');
            }

            $db->beginTransaction();
            if ($id !== false && $id !== null && $id > 0) {
                $save = $db->prepare("
                    UPDATE rooms SET category_id=:category_id,floor_id=:floor_id,code=:code,name=:name,
                        capacity=:capacity,hourly_rate=:hourly_rate,extension_rate=:extension_rate,
                        description=:description,status=:status,is_active=:is_active
                    WHERE id=:id
                ");
                $save->execute([
                    'category_id' => (int) $categoryId,
                    'floor_id' => (int) $floorId,
                    'code' => $code,
                    'name' => $name,
                    'capacity' => (int) $capacity,
                    'hourly_rate' => number_format((float) $hourlyRate, 2, '.', ''),
                    'extension_rate' => number_format((float) $extensionRate, 2, '.', ''),
                    'description' => $description !== '' ? $description : null,
                    'status' => $status,
                    'is_active' => $active,
                    'id' => (int) $id,
                ]);
                $roomId = (int) $id;
                $action = 'room_updated';
            } else {
                $save = $db->prepare("
                    INSERT INTO rooms (
                        category_id,floor_id,code,name,capacity,hourly_rate,extension_rate,
                        description,status,is_active
                    ) VALUES (
                        :category_id,:floor_id,:code,:name,:capacity,:hourly_rate,:extension_rate,
                        :description,:status,:is_active
                    )
                ");
                $save->execute([
                    'category_id' => (int) $categoryId,
                    'floor_id' => (int) $floorId,
                    'code' => $code,
                    'name' => $name,
                    'capacity' => (int) $capacity,
                    'hourly_rate' => number_format((float) $hourlyRate, 2, '.', ''),
                    'extension_rate' => number_format((float) $extensionRate, 2, '.', ''),
                    'description' => $description !== '' ? $description : null,
                    'status' => $status,
                    'is_active' => $active,
                ]);
                $roomId = (int) $db->lastInsertId();
                $action = 'room_created';
            }

            $deleteLinks = $db->prepare("DELETE FROM room_amenities WHERE room_id=:room_id");
            $deleteLinks->execute(['room_id' => $roomId]);
            $link = $db->prepare("INSERT INTO room_amenities (room_id,amenity_id) VALUES (:room_id,:amenity_id)");
            foreach (array_unique($selectedAmenities) as $amenityId) {
                $link->execute(['room_id' => $roomId, 'amenity_id' => $amenityId]);
            }

            $imagePath = trim((string) ($_POST['image_path'] ?? ''));
            if ($imagePath !== '') {
                if (mb_strlen($imagePath) > 255) {
                    throw new DomainException('Image path must be 255 characters or fewer.');
                }
                $primary = isset($_POST['image_primary']) ? 1 : 0;
                if ($primary) {
                    $unset = $db->prepare("UPDATE room_images SET is_primary=0 WHERE room_id=:room_id");
                    $unset->execute(['room_id' => $roomId]);
                }
                $image = $db->prepare("INSERT INTO room_images (room_id,file_path,is_primary) VALUES (:room_id,:path,:primary)");
                $image->execute(['room_id' => $roomId, 'path' => $imagePath, 'primary' => $primary]);
            }

            ManagerAccess::recordAudit($db, (int) $_SESSION['user']['id'], $action, 'room', $roomId, 'Saved room ' . $code . ' (' . $status . ')');
            $db->commit();
            ManagerAccess::setFlash('success', 'Room saved.');
            header('Location: rooms.php');
            exit;
        } catch (DomainException $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $errors[] = $exception->getMessage();
        } catch (PDOException $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $errors[] = $exception->getCode() === '23000'
                ? 'Room code must be unique and selected category/floor/amenities must exist.'
                : 'Unable to save the room.';
        } catch (Throwable) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $errors[] = 'Unable to save the room.';
        }
    }
}

$editing = null;
if ($editId > 0) {
    $get = $db->prepare("SELECT * FROM rooms WHERE id=:id");
    $get->execute(['id' => $editId]);
    $editing = $get->fetch() ?: null;
    if ($editing) {
        $a = $db->prepare("SELECT amenity_id FROM room_amenities WHERE room_id=:id");
        $a->execute(['id' => $editId]);
        $editing['amenity_ids'] = array_map('intval', $a->fetchAll(PDO::FETCH_COLUMN));
        $im = $db->prepare("SELECT file_path,is_primary FROM room_images WHERE room_id=:id ORDER BY is_primary DESC,id");
        $im->execute(['id' => $editId]);
        $editing['images'] = $im->fetchAll();
    }
}
$rooms = $db->query("
    SELECT r.*,c.name AS category_name,f.name AS floor_name
    FROM rooms r JOIN room_categories c ON c.id=r.category_id
    JOIN floors f ON f.id=r.floor_id ORDER BY r.name
")->fetchAll();
$csrf = Auth::csrfToken();

ob_start();
?>
<div class="manager-page-heading"><div><p class="eyebrow">Room setup</p><h1>Rooms</h1></div><a class="secondary-button" href="catalog.php">Manage categories & amenities</a></div>
<?php if ($flash): ?><div class="manager-alert <?= View::e($flash['type']) ?>"><?= View::e($flash['message']) ?></div><?php endif; ?>
<?php if ($errors): ?><div class="manager-alert error"><ul><?php foreach ($errors as $error): ?><li><?= View::e($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<section class="manager-panel">
    <h2><?= $editing ? 'Edit ' . View::e($editing['name']) : 'Add room' ?></h2>
    <form method="post" class="manager-form manager-form-grid">
        <input type="hidden" name="csrf_token" value="<?= View::e($csrf) ?>">
        <?php if ($editing): ?><input type="hidden" name="room_id" value="<?= (int) $editing['id'] ?>"><?php endif; ?>
        <div class="field"><label for="code">Room code</label><input id="code" name="code" maxlength="20" required value="<?= View::e($editing['code'] ?? '') ?>"></div>
        <div class="field"><label for="name">Room name</label><input id="name" name="name" maxlength="80" required value="<?= View::e($editing['name'] ?? '') ?>"></div>
        <div class="field"><label for="category_id">Category</label><select id="category_id" name="category_id" required><option value="">Select</option><?php foreach ($categories as $category): ?><option value="<?= (int) $category['id'] ?>" <?= (int) ($editing['category_id'] ?? 0) === (int) $category['id'] ? 'selected' : '' ?>><?= View::e($category['name']) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="floor_id">Floor</label><select id="floor_id" name="floor_id" required><option value="">Select</option><?php foreach ($floors as $floor): ?><option value="<?= (int) $floor['id'] ?>" <?= (int) ($editing['floor_id'] ?? 0) === (int) $floor['id'] ? 'selected' : '' ?>><?= View::e($floor['name']) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="capacity">Capacity</label><input id="capacity" name="capacity" type="number" min="1" max="65535" required value="<?= View::e($editing['capacity'] ?? '1') ?>"></div>
        <div class="field"><label for="hourly_rate">Hourly rate</label><input id="hourly_rate" name="hourly_rate" type="number" min="0" step="0.01" required value="<?= View::e($editing['hourly_rate'] ?? '0.00') ?>"></div>
        <div class="field"><label for="extension_rate">Extension rate</label><input id="extension_rate" name="extension_rate" type="number" min="0" step="0.01" required value="<?= View::e($editing['extension_rate'] ?? '0.00') ?>"></div>
        <div class="field"><label for="status">Room status</label><select id="status" name="status"><?php foreach (['available','occupied','cleaning','maintenance'] as $status): ?><option value="<?= $status ?>" <?= ($editing['status'] ?? 'available') === $status ? 'selected' : '' ?>><?= View::e(ucfirst($status)) ?></option><?php endforeach; ?></select></div>
        <div class="field full-width"><label for="description">Description</label><textarea id="description" name="description" rows="3"><?= View::e($editing['description'] ?? '') ?></textarea></div>
        <fieldset class="manager-checkboxes full-width"><legend>Amenities</legend><?php foreach ($amenities as $amenity): ?><label><input type="checkbox" name="amenities[]" value="<?= (int) $amenity['id'] ?>" <?= in_array((int) $amenity['id'], $editing['amenity_ids'] ?? [], true) ? 'checked' : '' ?>> <?= View::e($amenity['name']) ?></label><?php endforeach; ?></fieldset>
        <div class="field"><label for="image_path">Add image path <span>(optional)</span></label><input id="image_path" name="image_path" maxlength="255" placeholder="assets/images/room.jpg"></div>
        <label class="manager-check"><input type="checkbox" name="image_primary" value="1"> Make added image primary</label>
        <label class="manager-check"><input type="checkbox" name="is_active" value="1" <?= !isset($editing['is_active']) || (int) $editing['is_active'] === 1 ? 'checked' : '' ?>> Active on public site</label>
        <div class="manager-form-actions"><button class="button" type="submit"><?= $editing ? 'Save room' : 'Add room' ?></button><?php if ($editing): ?><a class="secondary-button" href="rooms.php">Cancel edit</a><?php endif; ?></div>
    </form>
    <?php if ($editing && $editing['images']): ?><p class="muted">Existing images: <?php foreach ($editing['images'] as $image): ?><?= View::e($image['file_path']) ?><?= (int) $image['is_primary'] ? ' (primary)' : '' ?>; <?php endforeach; ?></p><?php endif; ?>
</section>
<div class="manager-table-wrap"><table class="manager-table">
    <thead><tr><th>Room</th><th>Category / Floor</th><th>Capacity</th><th>Rates</th><th>Status</th><th>Public</th><th></th></tr></thead>
    <tbody><?php foreach ($rooms as $room): ?><tr>
        <td><?= View::e($room['name']) ?><br><span><?= View::e($room['code']) ?></span></td>
        <td><?= View::e($room['category_name']) ?> / <?= View::e($room['floor_name']) ?></td>
        <td><?= (int) $room['capacity'] ?></td>
        <td>₱<?= number_format((float) $room['hourly_rate'], 2) ?>/hr<br><span>₱<?= number_format((float) $room['extension_rate'], 2) ?> extension</span></td>
        <td><?= View::e(ucfirst($room['status'])) ?></td><td><?= (int) $room['is_active'] ? 'Active' : 'Hidden' ?></td>
        <td><a class="text-link" href="rooms.php?edit=<?= (int) $room['id'] ?>">Edit</a></td>
    </tr><?php endforeach; ?></tbody>
</table></div>
<?php
$pageTitle = 'Rooms';
$body = ob_get_clean();
require __DIR__ . '/_render.php';
