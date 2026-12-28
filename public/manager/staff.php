<?php

declare(strict_types=1);

$managerPermission = 'manager.staff.manage';
require_once __DIR__ . '/_bootstrap.php';

$errors = [];
$flash = ManagerAccess::consumeFlash();
$search = trim((string) ($_GET['search'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::verifyCsrf($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please reload and try again.';
    } else {
        $action = trim((string) ($_POST['action'] ?? ''));
        try {
            if ($action === 'create') {
                $name = trim((string) ($_POST['full_name'] ?? ''));
                $email = strtolower(trim((string) ($_POST['email'] ?? '')));
                $password = (string) ($_POST['password'] ?? '');
                if ($name === '' || mb_strlen($name) > 120) {
                    throw new DomainException('Enter a staff name of at most 120 characters.');
                }
                if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 150) {
                    throw new DomainException('Enter a valid email address.');
                }
                if (strlen($password) < 8) {
                    throw new DomainException('Staff password must contain at least 8 characters.');
                }
                $role = $db->prepare("SELECT id FROM roles WHERE name='staff'");
                $role->execute();
                $roleId = $role->fetchColumn();
                if ($roleId === false) {
                    throw new RuntimeException('The staff role is missing from the database.');
                }
                $db->beginTransaction();
                $insert = $db->prepare("
                    INSERT INTO users (role_id,email,password_hash,full_name,status)
                    VALUES (:role_id,:email,:password_hash,:full_name,'active')
                ");
                $insert->execute([
                    'role_id' => (int) $roleId,
                    'email' => $email,
                    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                    'full_name' => $name,
                ]);
                $id = (int) $db->lastInsertId();
                ManagerAccess::recordAudit($db, (int) $_SESSION['user']['id'], 'staff_created', 'user', $id, 'Created staff account.');
                $db->commit();
                ManagerAccess::setFlash('success', 'Staff account created.');
                header('Location: staff.php');
                exit;
            }

            if ($action === 'update') {
                $id = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
                $name = trim((string) ($_POST['full_name'] ?? ''));
                $email = strtolower(trim((string) ($_POST['email'] ?? '')));
                $status = trim((string) ($_POST['status'] ?? ''));
                $password = (string) ($_POST['password'] ?? '');
                if ($id === false || $id === null || $name === '' || mb_strlen($name) > 120) {
                    throw new DomainException('Select a staff account and enter a valid name.');
                }
                if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 150) {
                    throw new DomainException('Enter a valid email address.');
                }
                if (!in_array($status, ['active', 'disabled'], true)) {
                    throw new DomainException('Select a valid account status.');
                }
                if ($password !== '' && strlen($password) < 8) {
                    throw new DomainException('New password must contain at least 8 characters.');
                }
                $db->beginTransaction();
                $check = $db->prepare("
                    SELECT u.id FROM users u
                    INNER JOIN roles r ON r.id=u.role_id
                    WHERE u.id=:id AND r.name='staff'
                    FOR UPDATE
                ");
                $check->execute(['id' => (int) $id]);
                if (!$check->fetchColumn()) {
                    throw new DomainException('Staff account not found.');
                }

                $params = ['name' => $name, 'email' => $email, 'status' => $status, 'id' => (int) $id];
                $sql = "UPDATE users SET full_name=:name,email=:email,status=:status";
                if ($password !== '') {
                    $sql .= ", password_hash=:password_hash";
                    $params['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
                }
                $sql .= " WHERE id=:id";
                $update = $db->prepare($sql);
                $update->execute($params);
                ManagerAccess::recordAudit($db, (int) $_SESSION['user']['id'], 'staff_updated', 'user', (int) $id, 'Updated staff account; status is ' . $status . '.');
                $db->commit();
                ManagerAccess::setFlash('success', 'Staff account updated.');
                header('Location: staff.php');
                exit;
            }

            throw new DomainException('Unsupported staff operation.');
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
                ? 'That email address is already in use.'
                : 'Unable to save the staff account.';
        } catch (Throwable) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $errors[] = 'Unable to save the staff account.';
        }
    }
}

$query = $db->prepare("
    SELECT u.id,u.full_name,u.email,u.status,u.created_at
    FROM users u
    INNER JOIN roles r ON r.id=u.role_id
    WHERE r.name='staff'
      AND (:search_name = '' OR u.full_name LIKE :name_search OR u.email LIKE :email_search)
    ORDER BY u.full_name
    LIMIT 300
");
$pattern = '%' . $search . '%';
$query->execute([
    'search_name' => $search,
    'name_search' => $pattern,
    'email_search' => $pattern,
]);
$staff = $query->fetchAll();

$csrf = Auth::csrfToken();
ob_start();
?>
<div class="manager-page-heading"><div><p class="eyebrow">Administration</p><h1>Staff accounts</h1></div></div>
<?php if ($flash): ?><div class="manager-alert <?= View::e($flash['type']) ?>"><?= View::e($flash['message']) ?></div><?php endif; ?>
<?php if ($errors): ?><div class="manager-alert error"><ul><?php foreach ($errors as $error): ?><li><?= View::e($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<section class="manager-panel">
    <h2>Create staff account</h2>
    <form method="post" class="manager-form manager-form-grid">
        <input type="hidden" name="csrf_token" value="<?= View::e($csrf) ?>">
        <input type="hidden" name="action" value="create">
        <div class="field"><label for="new-name">Full name</label><input id="new-name" name="full_name" maxlength="120" required></div>
        <div class="field"><label for="new-email">Email</label><input id="new-email" name="email" type="email" maxlength="150" required></div>
        <div class="field"><label for="new-password">Temporary password</label><input id="new-password" name="password" type="password" minlength="8" required autocomplete="new-password"></div>
        <button class="button" type="submit">Create staff account</button>
    </form>
</section>
<form class="manager-filter" method="get">
    <div class="field"><label for="search">Search staff</label><input id="search" name="search" value="<?= View::e($search) ?>" placeholder="Name or email"></div>
    <button class="secondary-button" type="submit">Search</button>
</form>
<div class="manager-table-wrap">
    <table class="manager-table">
        <thead><tr><th>Staff member</th><th>Email</th><th>Status</th><th>Account action</th></tr></thead>
        <tbody>
        <?php foreach ($staff as $member): ?>
            <tr>
                <td colspan="4">
                    <form method="post" class="inline-edit-form">
                        <input type="hidden" name="csrf_token" value="<?= View::e($csrf) ?>">
                        <input type="hidden" name="action" value="update">
                        <input type="hidden" name="user_id" value="<?= (int) $member['id'] ?>">
                        <input aria-label="Staff name" name="full_name" value="<?= View::e($member['full_name']) ?>" maxlength="120" required>
                        <input aria-label="Staff email" name="email" type="email" value="<?= View::e($member['email']) ?>" maxlength="150" required>
                        <select aria-label="Staff status" name="status">
                            <option value="active" <?= $member['status'] === 'active' ? 'selected' : '' ?>>Active</option>
                            <option value="disabled" <?= $member['status'] === 'disabled' ? 'selected' : '' ?>>Disabled</option>
                        </select>
                        <input aria-label="Optional new password" name="password" type="password" minlength="8" placeholder="New password (optional)" autocomplete="new-password">
                        <button class="secondary-button" type="submit">Save changes</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$staff): ?><tr><td class="table-empty">No staff accounts found.</td></tr><?php endif; ?>
        </tbody>
    </table>
</div>
<?php
$pageTitle = 'Staff accounts';
$body = ob_get_clean();
require __DIR__ . '/_render.php';
