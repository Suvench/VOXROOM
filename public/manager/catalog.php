<?php

declare(strict_types=1);

$managerPermission = 'manager.rooms.manage';
require_once __DIR__ . '/_bootstrap.php';

$errors = [];
$flash = ManagerAccess::consumeFlash();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::verifyCsrf($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please reload and try again.';
    } else {
        $action = trim((string) ($_POST['action'] ?? ''));
        $kind = trim((string) ($_POST['kind'] ?? ''));
        $name = trim((string) ($_POST['name'] ?? ''));
        $description = trim((string) ($_POST['description'] ?? ''));
        try {
            if (!in_array($kind, ['category', 'amenity'], true)) {
                throw new DomainException('Select a category or amenity.');
            }
            if (in_array($action, ['create', 'update'], true)) {
                $limit = $kind === 'category' ? 50 : 60;
                if ($name === '' || mb_strlen($name) > $limit) {
                    throw new DomainException('Enter a valid name within the field length.');
                }
                if ($kind === 'category' && mb_strlen($description) > 65535) {
                    throw new DomainException('Category description is too long.');
                }

                $db->beginTransaction();
                if ($action === 'create') {
                    if ($kind === 'category') {
                        $statement = $db->prepare("INSERT INTO room_categories (name,description) VALUES (:name,:description)");
                        $statement->execute(['name' => $name, 'description' => $description !== '' ? $description : null]);
                        $id = (int) $db->lastInsertId();
                    } else {
                        $statement = $db->prepare("INSERT INTO amenities (name) VALUES (:name)");
                        $statement->execute(['name' => $name]);
                        $id = (int) $db->lastInsertId();
                    }
                } else {
                    $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
                    if ($id === false || $id === null) {
                        throw new DomainException('Choose a valid item to update.');
                    }
                    if ($kind === 'category') {
                        $statement = $db->prepare("UPDATE room_categories SET name=:name,description=:description WHERE id=:id");
                        $statement->execute(['name' => $name, 'description' => $description !== '' ? $description : null, 'id' => (int) $id]);
                    } else {
                        $statement = $db->prepare("UPDATE amenities SET name=:name WHERE id=:id");
                        $statement->execute(['name' => $name, 'id' => (int) $id]);
                    }
                }
                ManagerAccess::recordAudit($db, (int) $_SESSION['user']['id'], $kind . '_' . $action, $kind, (int) $id, 'Saved ' . $kind . ': ' . $name);
                $db->commit();
                ManagerAccess::setFlash('success', ucfirst($kind) . ' saved.');
                header('Location: catalog.php');
                exit;
            }

            if ($action === 'delete') {
                $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
                if ($id === false || $id === null) {
                    throw new DomainException('Choose an item to remove.');
                }
                $db->beginTransaction();
                if ($kind === 'category') {
                    $use = $db->prepare("
                        SELECT (SELECT COUNT(*) FROM rooms WHERE category_id=:room_cat)
                             + (SELECT COUNT(*) FROM packages WHERE category_id=:package_cat)
                    ");
                    $use->execute(['room_cat' => (int) $id, 'package_cat' => (int) $id]);
                    if ((int) $use->fetchColumn() > 0) {
                        throw new DomainException('This category is in use by rooms or packages and cannot be removed.');
                    }
                    $delete = $db->prepare("DELETE FROM room_categories WHERE id=:id");
                    $delete->execute(['id' => (int) $id]);
                } else {
                    $use = $db->prepare("SELECT COUNT(*) FROM room_amenities WHERE amenity_id=:id");
                    $use->execute(['id' => (int) $id]);
                    if ((int) $use->fetchColumn() > 0) {
                        throw new DomainException('This amenity is assigned to rooms and cannot be removed.');
                    }
                    $delete = $db->prepare("DELETE FROM amenities WHERE id=:id");
                    $delete->execute(['id' => (int) $id]);
                }
                ManagerAccess::recordAudit($db, (int) $_SESSION['user']['id'], $kind . '_deleted', $kind, (int) $id, 'Removed unused ' . $kind . ' #' . (int) $id);
                $db->commit();
                ManagerAccess::setFlash('success', ucfirst($kind) . ' removed.');
                header('Location: catalog.php');
                exit;
            }

            throw new DomainException('Unsupported catalog operation.');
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
                ? 'That name is already in use or the item is still referenced.'
                : 'Unable to save the catalog item.';
        } catch (Throwable) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $errors[] = 'Unable to save the catalog item.';
        }
    }
}

$categories = $db->query("SELECT id,name,description FROM room_categories ORDER BY name")->fetchAll();
$amenities = $db->query("SELECT id,name FROM amenities ORDER BY name")->fetchAll();
$csrf = Auth::csrfToken();

ob_start();
?>
<div class="manager-page-heading"><div><p class="eyebrow">Room setup</p><h1>Categories & amenities</h1></div></div>
<?php if ($flash): ?><div class="manager-alert <?= View::e($flash['type']) ?>"><?= View::e($flash['message']) ?></div><?php endif; ?>
<?php if ($errors): ?><div class="manager-alert error"><ul><?php foreach ($errors as $error): ?><li><?= View::e($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<div class="manager-two-column">
    <section class="manager-panel">
        <h2>Add room category</h2>
        <form method="post" class="manager-form">
            <input type="hidden" name="csrf_token" value="<?= View::e($csrf) ?>"><input type="hidden" name="action" value="create"><input type="hidden" name="kind" value="category">
            <div class="field"><label for="category-name">Name</label><input id="category-name" name="name" maxlength="50" required></div>
            <div class="field"><label for="category-description">Description</label><textarea id="category-description" name="description" rows="3"></textarea></div>
            <button class="button" type="submit">Add category</button>
        </form>
        <h2>Existing categories</h2>
        <?php foreach ($categories as $category): ?>
            <div class="manager-list-edit">
                <form method="post" class="manager-form">
                    <input type="hidden" name="csrf_token" value="<?= View::e($csrf) ?>"><input type="hidden" name="action" value="update"><input type="hidden" name="kind" value="category"><input type="hidden" name="id" value="<?= (int) $category['id'] ?>">
                    <label>Name <input name="name" value="<?= View::e($category['name']) ?>" maxlength="50" required></label>
                    <label>Description <textarea name="description" rows="2"><?= View::e($category['description']) ?></textarea></label>
                    <button class="secondary-button" type="submit">Save</button>
                </form>
                <form method="post" data-confirm="Remove this unused category?">
                    <input type="hidden" name="csrf_token" value="<?= View::e($csrf) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="kind" value="category"><input type="hidden" name="id" value="<?= (int) $category['id'] ?>">
                    <button class="danger-button" type="submit">Remove unused</button>
                </form>
            </div>
        <?php endforeach; ?>
    </section>
    <section class="manager-panel">
        <h2>Add amenity</h2>
        <form method="post" class="manager-form">
            <input type="hidden" name="csrf_token" value="<?= View::e($csrf) ?>"><input type="hidden" name="action" value="create"><input type="hidden" name="kind" value="amenity">
            <div class="field"><label for="amenity-name">Name</label><input id="amenity-name" name="name" maxlength="60" required></div>
            <button class="button" type="submit">Add amenity</button>
        </form>
        <h2>Existing amenities</h2>
        <?php foreach ($amenities as $amenity): ?>
            <div class="manager-list-edit compact">
                <form method="post" class="manager-form-inline">
                    <input type="hidden" name="csrf_token" value="<?= View::e($csrf) ?>"><input type="hidden" name="action" value="update"><input type="hidden" name="kind" value="amenity"><input type="hidden" name="id" value="<?= (int) $amenity['id'] ?>">
                    <input name="name" value="<?= View::e($amenity['name']) ?>" maxlength="60" required aria-label="Amenity name">
                    <button class="secondary-button" type="submit">Save</button>
                </form>
                <form method="post" data-confirm="Remove this unused amenity?">
                    <input type="hidden" name="csrf_token" value="<?= View::e($csrf) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="kind" value="amenity"><input type="hidden" name="id" value="<?= (int) $amenity['id'] ?>">
                    <button class="danger-button" type="submit">Remove unused</button>
                </form>
            </div>
        <?php endforeach; ?>
    </section>
</div>
<?php
$pageTitle = 'Categories & amenities';
$body = ob_get_clean();
require __DIR__ . '/_render.php';
