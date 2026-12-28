<?php

declare(strict_types=1);

$managerPermission = 'manager.permissions.manage';
require_once __DIR__ . '/_bootstrap.php';

$errors = [];
$flash = ManagerAccess::consumeFlash();
$roles = $db->query("SELECT id,name FROM roles ORDER BY id")->fetchAll();
$catalog = ManagerAccess::permissionCatalog();
$permissionRows = $db->query("SELECT id,code,description FROM permissions ORDER BY code")->fetchAll();
$idsByCode = [];
foreach ($permissionRows as $permission) {
    $idsByCode[$permission['code']] = (int) $permission['id'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::verifyCsrf($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please reload and try again.';
    } else {
        $assignments = is_array($_POST['permissions'] ?? null) ? $_POST['permissions'] : [];
        $db->beginTransaction();
        try {
            $managerRoleId = 0;
            foreach ($roles as $role) {
                if ($role['name'] === 'manager') {
                    $managerRoleId = (int) $role['id'];
                    break;
                }
            }
            $managerSelected = array_map('intval', $assignments[$managerRoleId] ?? []);
            foreach (['manager.dashboard.view','manager.permissions.manage'] as $requiredCode) {
                if (!isset($idsByCode[$requiredCode]) || !in_array($idsByCode[$requiredCode], $managerSelected, true)) {
                    throw new DomainException('The manager role must retain dashboard access and permission-management access.');
                }
            }

            $delete = $db->prepare("DELETE FROM role_permissions WHERE role_id=:role_id");
            $insert = $db->prepare("INSERT INTO role_permissions (role_id,permission_id) VALUES (:role_id,:permission_id)");
            foreach ($roles as $role) {
                $roleId = (int) $role['id'];
                $selected = array_unique(array_map('intval', $assignments[$roleId] ?? []));
                foreach ($selected as $permissionId) {
                    if (!in_array($permissionId, array_values($idsByCode), true)) {
                        throw new DomainException('An invalid permission was selected.');
                    }
                }
                $delete->execute(['role_id' => $roleId]);
                foreach ($selected as $permissionId) {
                    $insert->execute(['role_id' => $roleId,'permission_id' => $permissionId]);
                }
            }
            ManagerAccess::recordAudit($db, (int) $_SESSION['user']['id'], 'role_permissions_updated', 'role', $managerRoleId, 'Updated role permission assignments');
            $db->commit();
            ManagerAccess::setFlash('success', 'Role permissions saved.');
            header('Location: permissions.php');
            exit;
        } catch (DomainException $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $errors[] = $exception->getMessage();
        } catch (Throwable) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $errors[] = 'Unable to save role permissions.';
        }
    }
}

$assigned = [];
$grantQuery = $db->query("SELECT role_id,permission_id FROM role_permissions");
foreach ($grantQuery->fetchAll() as $grant) {
    $assigned[(int) $grant['role_id']][] = (int) $grant['permission_id'];
}
$csrf = Auth::csrfToken();

ob_start();
?>
<div class="manager-page-heading"><div><p class="eyebrow">Access control</p><h1>Role permissions</h1></div></div>
<?php if ($flash): ?><div class="manager-alert <?= View::e($flash['type']) ?>"><?= View::e($flash['message']) ?></div><?php endif; ?>
<?php if ($errors): ?><div class="manager-alert error"><ul><?php foreach ($errors as $error): ?><li><?= View::e($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<form method="post" class="manager-panel" data-confirm="Apply these permissions to the selected roles?">
    <input type="hidden" name="csrf_token" value="<?= View::e($csrf) ?>">
    <p>Assignments are role-wide. Manager pages also require an active account with the manager role. The manager role must keep dashboard and permission-management access to avoid locking out administration.</p>
    <div class="permission-grid">
        <?php foreach ($roles as $role): ?>
            <section class="permission-role">
                <h2><?= View::e(ucfirst($role['name'])) ?></h2>
                <?php foreach ($permissionRows as $permission): ?>
                    <label><input type="checkbox" name="permissions[<?= (int) $role['id'] ?>][]" value="<?= (int) $permission['id'] ?>" <?= in_array((int) $permission['id'], $assigned[(int) $role['id']] ?? [], true) ? 'checked' : '' ?>> <span><?= View::e($permission['code']) ?><small><?= View::e($permission['description']) ?></small></span></label>
                <?php endforeach; ?>
            </section>
        <?php endforeach; ?>
    </div>
    <button class="button" type="submit">Save role permissions</button>
</form>
<?php
$pageTitle = 'Role permissions';
$body = ob_get_clean();
require __DIR__ . '/_render.php';
