<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../src/Support/View.php';
require_once __DIR__ . '/../src/Support/Auth.php';
require_once __DIR__ . '/../src/Models\AuthRepository.php';

$errors = [];
$values = [
    'full_name' => '',
    'email' => '',
    'phone' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $values['full_name'] = trim((string) ($_POST['full_name'] ?? ''));
    $values['email'] = trim((string) ($_POST['email'] ?? ''));
    $values['phone'] = trim((string) ($_POST['phone'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

    if (!Auth::verifyCsrf($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please try again.';
    }
    if ($values['full_name'] === '') {
        $errors[] = 'Full name is required.';
    } elseif (mb_strlen($values['full_name']) > 120) {
        $errors[] = 'Full name must be 120 characters or fewer.';
    }
    if ($values['email'] === '') {
        $errors[] = 'Email address is required.';
    } elseif (!filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Enter a valid email address.';
    } elseif (mb_strlen($values['email']) > 150) {
        $errors[] = 'Email address must be 150 characters or fewer.';
    }
    if ($values['phone'] !== '' && mb_strlen($values['phone']) > 30) {
        $errors[] = 'Phone number must be 30 characters or fewer.';
    }
    if ($password === '') {
        $errors[] = 'Password is required.';
    } elseif (strlen($password) < 8) {
        $errors[] = 'Password must be at least 8 characters.';
    }
    if ($password !== $confirmPassword) {
        $errors[] = 'Password confirmation does not match.';
    }

    if ($errors === []) {
        $repository = new AuthRepository(databaseConnection());

        if ($repository->findByEmail(strtolower($values['email']))) {
            $errors[] = 'An account with this email already exists.';
        } else {
            try {
                $userId = $repository->createCustomer(
                    $values['full_name'],
                    strtolower($values['email']),
                    password_hash($password, PASSWORD_DEFAULT),
                    $values['phone'] !== '' ? $values['phone'] : null
                );
                $user = $repository->findByEmail(strtolower($values['email']));

                if ($user !== null) {
                    Auth::login($user);
                    header('Location: account.php');
                    exit;
                }

                $errors[] = 'Registration succeeded, but automatic login failed.';
            } catch (PDOException $exception) {
                $errors[] = 'Unable to create the account. Please try again.';
            } catch (RuntimeException $exception) {
                $errors[] = $exception->getMessage();
            }
        }
    }
}

ob_start();
?>
<section class="auth-layout">
    <div class="auth-panel">
        <p class="eyebrow">Create account</p>
        <h1>Register as a customer</h1>

        <?php if ($errors): ?>
            <div class="notice error" role="alert">
                <ul>
                    <?php foreach ($errors as $error): ?>
                        <li><?= View::e($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <form class="auth-form" method="post" action="register.php">
            <input type="hidden" name="csrf_token" value="<?= View::e(Auth::csrfToken()) ?>">
            <div class="field">
                <label for="full_name">Full name</label>
                <input id="full_name" name="full_name" type="text" maxlength="120" required value="<?= View::e($values['full_name']) ?>" autocomplete="name">
            </div>
            <div class="field">
                <label for="email">Email address</label>
                <input id="email" name="email" type="email" maxlength="150" required value="<?= View::e($values['email']) ?>" autocomplete="email">
            </div>
            <div class="field">
                <label for="phone">Phone number <span>(optional)</span></label>
                <input id="phone" name="phone" type="tel" maxlength="30" value="<?= View::e($values['phone']) ?>" autocomplete="tel">
            </div>
            <div class="field">
                <label for="password">Password</label>
                <input id="password" name="password" type="password" minlength="8" required autocomplete="new-password">
            </div>
            <div class="field">
                <label for="confirm_password">Confirm password</label>
                <input id="confirm_password" name="confirm_password" type="password" minlength="8" required autocomplete="new-password">
            </div>
            <button class="button" type="submit">Create account</button>
        </form>

        <p class="auth-switch">Already registered? <a href="login.php">Log in</a></p>
    </div>
</section>
<?php
View::layout('Register', ob_get_clean());
