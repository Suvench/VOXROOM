<?php

declare(strict_types=1);

$managerPermission = 'manager.customers.manage';
require_once __DIR__ . '/_bootstrap.php';

$errors = [];
$flash = ManagerAccess::consumeFlash();
$search = trim((string) ($_GET['search'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::verifyCsrf($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please reload and try again.';
    } else {
        $id = filter_var($_POST['customer_id'] ?? null, FILTER_VALIDATE_INT);
        $name = trim((string) ($_POST['full_name'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $status = trim((string) ($_POST['status'] ?? 'active'));

        try {
            if ($id === false || $id === null || $name === '' || mb_strlen($name) > 120) {
                throw new DomainException('Select a customer and enter a valid name.');
            }
            if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 150)) {
                throw new DomainException('Enter a valid customer email address.');
            }
            if (mb_strlen($phone) > 30 || !in_array($status, ['active', 'disabled'], true)) {
                throw new DomainException('Phone or account status is invalid.');
            }

            $db->beginTransaction();
            $current = $db->prepare("
                SELECT c.user_id FROM customers c WHERE c.id=:id FOR UPDATE
            ");
            $current->execute(['id' => (int) $id]);
            $userId = $current->fetchColumn();
            if ($userId === false) {
                throw new DomainException('Customer record not found.');
            }
            if ($userId !== null && $email === '') {
                throw new DomainException('A login-enabled customer must keep an email address.');
            }

            $update = $db->prepare("
                UPDATE customers SET full_name=:name,email=:email,phone=:phone WHERE id=:id
            ");
            $update->execute([
                'name' => $name,
                'email' => $email !== '' ? $email : null,
                'phone' => $phone !== '' ? $phone : null,
                'id' => (int) $id,
            ]);

            if ($userId !== null) {
                $updateUser = $db->prepare("
                    UPDATE users SET full_name=:name,email=:email,status=:status WHERE id=:user_id
                ");
                $updateUser->execute([
                    'name' => $name,
                    'email' => $email,
                    'status' => $status,
                    'user_id' => (int) $userId,
                ]);
            } elseif ($status === 'disabled') {
                throw new DomainException('This customer has no login account to disable.');
            }

            ManagerAccess::recordAudit($db, (int) $_SESSION['user']['id'], 'customer_updated', 'customer', (int) $id, 'Updated customer record.');
            $db->commit();
            ManagerAccess::setFlash('success', 'Customer record updated.');
            header('Location: customers.php');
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
                ? 'That email address is already in use.'
                : 'Unable to update the customer record.';
        } catch (Throwable) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $errors[] = 'Unable to update the customer record.';
        }
    }
}

$query = $db->prepare("
    SELECT c.id,c.user_id,c.full_name,c.email,c.phone,c.created_at,
           COALESCE(u.status,'no_login') AS account_status,
           COUNT(b.id) AS booking_count
    FROM customers c
    LEFT JOIN users u ON u.id=c.user_id
    LEFT JOIN bookings b ON b.customer_id=c.id
    WHERE (:search_empty='' OR c.full_name LIKE :name_search OR c.email LIKE :email_search OR c.phone LIKE :phone_search)
    GROUP BY c.id
    ORDER BY c.full_name
    LIMIT 300
");
$pattern = '%' . $search . '%';
$query->execute([
    'search_empty' => $search,
    'name_search' => $pattern,
    'email_search' => $pattern,
    'phone_search' => $pattern,
]);
$customers = $query->fetchAll();
$csrf = Auth::csrfToken();

ob_start();
?>
<div class="manager-page-heading"><div><p class="eyebrow">Administration</p><h1>Customer records</h1></div></div>
<?php if ($flash): ?><div class="manager-alert <?= View::e($flash['type']) ?>"><?= View::e($flash['message']) ?></div><?php endif; ?>
<?php if ($errors): ?><div class="manager-alert error"><ul><?php foreach ($errors as $error): ?><li><?= View::e($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<form class="manager-filter" method="get">
    <div class="field"><label for="search">Search customers</label><input id="search" name="search" value="<?= View::e($search) ?>" placeholder="Name, email, or phone"></div>
    <button class="secondary-button" type="submit">Search</button>
</form>
<div class="manager-table-wrap">
    <table class="manager-table">
        <thead><tr><th>Customer</th><th>Email</th><th>Phone</th><th>Bookings</th><th>Login status</th><th>Save</th></tr></thead>
        <tbody>
        <?php foreach ($customers as $customer): ?>
            <tr><td colspan="6">
                <form method="post" class="inline-edit-form customer-edit-form">
                    <input type="hidden" name="csrf_token" value="<?= View::e($csrf) ?>">
                    <input type="hidden" name="customer_id" value="<?= (int) $customer['id'] ?>">
                    <input aria-label="Customer name" name="full_name" value="<?= View::e($customer['full_name']) ?>" maxlength="120" required>
                    <input aria-label="Customer email" name="email" type="email" value="<?= View::e($customer['email']) ?>" maxlength="150">
                    <input aria-label="Customer phone" name="phone" value="<?= View::e($customer['phone']) ?>" maxlength="30">
                    <span><?= (int) $customer['booking_count'] ?></span>
                    <?php if ($customer['user_id'] !== null): ?>
                        <select aria-label="Customer login status" name="status">
                            <option value="active" <?= $customer['account_status'] === 'active' ? 'selected' : '' ?>>Active login</option>
                            <option value="disabled" <?= $customer['account_status'] === 'disabled' ? 'selected' : '' ?>>Disabled login</option>
                        </select>
                    <?php else: ?>
                        <span>No login</span><input type="hidden" name="status" value="active">
                    <?php endif; ?>
                    <button class="secondary-button" type="submit">Save</button>
                </form>
            </td></tr>
        <?php endforeach; ?>
        <?php if (!$customers): ?><tr><td class="table-empty">No customer records found.</td></tr><?php endif; ?>
        </tbody>
    </table>
</div>
<?php
$pageTitle = 'Customers';
$body = ob_get_clean();
require __DIR__ . '/_render.php';
