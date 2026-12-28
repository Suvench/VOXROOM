<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../src/Support/View.php';
require_once __DIR__ . '/../src/Support/Auth.php';
require_once __DIR__ . '/../src/Models/AuditLogRepository.php';
require_once __DIR__ . '/../src/Models\AuthRepository.php';

if (Auth::isCustomer() || Auth::isStaffOrManager()) {
    $roleName = $_SESSION['user']['role_name'];
    $destination = $roleName === 'manager'
        ? 'manager/index.php'
        : ($roleName === 'staff' ? 'staff/index.php' : 'account.php');
    header('Location: ' . $destination);
    exit;
}

$errors = [];
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim((string) ($_POST['email'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if (!Auth::verifyCsrf($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please try again.';
    } elseif ($email === '' || $password === '') {
        $errors[] = 'Email address and password are required.';
    } else {
        $db = databaseConnection();
        $user = (new AuthRepository($db))->findByEmail(strtolower($email));

        if (
            $user === null
            || $user['status'] !== 'active'
            || !in_array($user['role_name'], ['customer', 'staff', 'manager'], true)
            || !password_verify($password, $user['password_hash'])
        ) {
            $errors[] = 'The email address or password is incorrect.';
        } else {
            AuditLogRepository::record(
                $db,
                (int) $user['id'],
                'login_succeeded',
                'authentication',
                (int) $user['id'],
                'Successful login.'
            );
            Auth::login($user);

            $defaultRedirect = match ($user['role_name']) {
                'customer' => 'account.php',
                'manager' => 'manager/index.php',
                default => 'staff/index.php',
            };
            $redirect = $_SESSION['auth_redirect'] ?? $defaultRedirect;
            unset($_SESSION['auth_redirect']);
            if (
                !is_string($redirect)
                || !str_starts_with($redirect, '/')
                || (str_starts_with($redirect, '/staff/') && !in_array($user['role_name'], ['staff', 'manager'], true))
                || (str_starts_with($redirect, '/manager/') && $user['role_name'] !== 'manager')
                || (str_starts_with($redirect, '/account.php') && $user['role_name'] !== 'customer')
            ) {
                $redirect = $defaultRedirect;
            }
            header('Location: ' . $redirect);
            exit;
        }
    }
}

ob_start();
?>
<section class="auth-layout">
    <div class="auth-panel">
        <p class="eyebrow">Customer access</p>
        <h1>Log in</h1>

        <?php if ($errors): ?>
            <div class="notice error" role="alert">
                <ul>
                    <?php foreach ($errors as $error): ?>
                        <li><?= View::e($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <form class="auth-form" method="post" action="login.php">
            <input type="hidden" name="csrf_token" value="<?= View::e(Auth::csrfToken()) ?>">
            <div class="field">
                <label for="email">Email address</label>
                <input id="email" name="email" type="email" maxlength="150" required value="<?= View::e($email) ?>" autocomplete="email">
            </div>
            <div class="field">
                <label for="password">Password</label>
                <input id="password" name="password" type="password" required autocomplete="current-password">
            </div>
            <button class="button" type="submit">Log in</button>
        </form>

        <p class="auth-switch">New customer? <a href="register.php">Create an account</a></p>
    </div>
</section>
<?php
View::layout('Login', ob_get_clean());
