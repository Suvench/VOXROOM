<?php

declare(strict_types=1);

$managerPermission = 'manager.packages.manage';
require_once __DIR__ . '/_bootstrap.php';

$errors = [];
$flash = ManagerAccess::consumeFlash();
$categories = $db->query("SELECT id,name FROM room_categories ORDER BY name")->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::verifyCsrf($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please reload and try again.';
    } else {
        $action = trim((string) ($_POST['action'] ?? ''));
        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
        $name = trim((string) ($_POST['name'] ?? ''));
        $categoryId = trim((string) ($_POST['category_id'] ?? ''));
        $duration = filter_var($_POST['duration_minutes'] ?? null, FILTER_VALIDATE_INT);
        $price = filter_var($_POST['price'] ?? null, FILTER_VALIDATE_FLOAT);
        $active = isset($_POST['is_active']) ? 1 : 0;
        try {
            if ($action === 'save') {
                if ($name === '' || mb_strlen($name) > 80 || $duration === false || $duration < 1 || $duration > 65535 || $price === false || $price < 0) {
                    throw new DomainException('Enter a valid package name, duration, and price.');
                }
                $categoryValue = null;
                if ($categoryId !== '') {
                    $validatedCategory = filter_var($categoryId, FILTER_VALIDATE_INT);
                    if ($validatedCategory === false) {
                        throw new DomainException('Select a valid room category.');
                    }
                    $categoryValue = (int) $validatedCategory;
                }
                $db->beginTransaction();
                if ($id !== false && $id !== null && $id > 0) {
                    $save = $db->prepare("
                        UPDATE packages
                        SET category_id=:category_id,name=:name,duration_minutes=:duration,
                            price=:price,is_active=:active
                        WHERE id=:id
                    ");
                    $save->execute([
                        'category_id' => $categoryValue,
                        'name' => $name,
                        'duration' => (int) $duration,
                        'price' => number_format((float) $price, 2, '.', ''),
                        'active' => $active,
                        'id' => (int) $id,
                    ]);
                    $packageId = (int) $id;
                    $actionName = 'package_updated';
                } else {
                    $save = $db->prepare("
                        INSERT INTO packages (category_id,name,duration_minutes,price,is_active)
                        VALUES (:category_id,:name,:duration,:price,:active)
                    ");
                    $save->execute([
                        'category_id' => $categoryValue,
                        'name' => $name,
                        'duration' => (int) $duration,
                        'price' => number_format((float) $price, 2, '.', ''),
                        'active' => $active,
                    ]);
                    $packageId = (int) $db->lastInsertId();
                    $actionName = 'package_created';
                }
                ManagerAccess::recordAudit($db, (int) $_SESSION['user']['id'], $actionName, 'package', $packageId, 'Saved package ' . $name);
                $db->commit();
                ManagerAccess::setFlash('success', 'Package saved.');
                header('Location: packages.php');
                exit;
            }

            if ($action === 'delete') {
                if ($id === false || $id === null) {
                    throw new DomainException('Select a valid package.');
                }
                $usage = $db->prepare("SELECT COUNT(*) FROM bookings WHERE package_id=:id");
                $usage->execute(['id' => (int) $id]);
                if ((int) $usage->fetchColumn() > 0) {
                    throw new DomainException('This package is referenced by bookings. Deactivate it instead.');
                }
                $db->beginTransaction();
                $delete = $db->prepare("DELETE FROM packages WHERE id=:id");
                $delete->execute(['id' => (int) $id]);
                ManagerAccess::recordAudit($db, (int) $_SESSION['user']['id'], 'package_deleted', 'package', (int) $id, 'Removed unused package');
                $db->commit();
                ManagerAccess::setFlash('success', 'Package removed.');
                header('Location: packages.php');
                exit;
            }
            throw new DomainException('Unsupported package operation.');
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
                ? 'Package name must be unique and the selected category must exist.'
                : 'Unable to save the package.';
        } catch (Throwable) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $errors[] = 'Unable to save the package.';
        }
    }
}

$packages = $db->query("
    SELECT p.*,c.name AS category_name FROM packages p
    LEFT JOIN room_categories c ON c.id=p.category_id
    ORDER BY p.name
")->fetchAll();
$csrf = Auth::csrfToken();

ob_start();
?>
<div class="manager-page-heading"><div><p class="eyebrow">Room setup</p><h1>Packages</h1></div></div>
<?php if ($flash): ?><div class="manager-alert <?= View::e($flash['type']) ?>"><?= View::e($flash['message']) ?></div><?php endif; ?>
<?php if ($errors): ?><div class="manager-alert error"><ul><?php foreach ($errors as $error): ?><li><?= View::e($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<section class="manager-panel">
    <h2>Add package</h2>
    <form method="post" class="manager-form manager-form-grid">
        <input type="hidden" name="csrf_token" value="<?= View::e($csrf) ?>"><input type="hidden" name="action" value="save">
        <div class="field"><label>Package name</label><input name="name" maxlength="80" required></div>
        <div class="field"><label>Category</label><select name="category_id"><option value="">All categories</option><?php foreach ($categories as $category): ?><option value="<?= (int) $category['id'] ?>"><?= View::e($category['name']) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label>Duration (minutes)</label><input name="duration_minutes" type="number" min="1" max="65535" required></div>
        <div class="field"><label>Price</label><input name="price" type="number" min="0" step="0.01" required></div>
        <label class="manager-check"><input type="checkbox" name="is_active" checked> Active</label>
        <button class="button" type="submit">Add package</button>
    </form>
</section>
<div class="manager-table-wrap"><table class="manager-table">
    <thead><tr><th>Package</th><th>Category</th><th>Duration</th><th>Price</th><th>Active</th><th>Save</th></tr></thead>
    <tbody><?php foreach ($packages as $package): ?><tr><td colspan="6">
        <form method="post" class="inline-edit-form package-edit-form">
            <input type="hidden" name="csrf_token" value="<?= View::e($csrf) ?>"><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int) $package['id'] ?>">
            <input aria-label="Package name" name="name" value="<?= View::e($package['name']) ?>" maxlength="80" required>
            <select aria-label="Package category" name="category_id"><option value="">All categories</option><?php foreach ($categories as $category): ?><option value="<?= (int) $category['id'] ?>" <?= (int) $package['category_id'] === (int) $category['id'] ? 'selected' : '' ?>><?= View::e($category['name']) ?></option><?php endforeach; ?></select>
            <input aria-label="Duration minutes" name="duration_minutes" type="number" min="1" max="65535" value="<?= (int) $package['duration_minutes'] ?>" required>
            <input aria-label="Package price" name="price" type="number" min="0" step="0.01" value="<?= View::e($package['price']) ?>" required>
            <label><input type="checkbox" name="is_active" <?= (int) $package['is_active'] ? 'checked' : '' ?>> Active</label>
            <button class="secondary-button" type="submit">Save</button>
        </form>
    </td></tr><?php endforeach; ?>
    <?php if (!$packages): ?><tr><td class="table-empty">No packages configured.</td></tr><?php endif; ?></tbody>
</table></div>
<?php
$pageTitle = 'Packages';
$body = ob_get_clean();
require __DIR__ . '/_render.php';
