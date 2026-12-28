<?php

declare(strict_types=1);

final class View
{
    public static function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    public static function layout(string $title, string $body): void
    {
        $inStaffArea = strpos((string) ($_SERVER['SCRIPT_NAME'] ?? ''), '/staff/') !== false;
        $basePath = $inStaffArea ? '../' : '';
        ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= self::e($title) ?> | <?= self::e(APP_NAME) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="stylesheet" href="<?= self::e($basePath) ?>assets/css/style.css">
</head>
<body>
    <header class="site-header">
        <div class="container header-inner">
            <a class="brand" href="<?= self::e($basePath) ?>index.php" aria-label="<?= self::e(APP_NAME) ?> home">
                <?= self::e(APP_NAME) ?>
            </a>
            <nav class="site-nav" aria-label="Primary navigation">
                <a href="<?= self::e($basePath) ?>index.php">Rooms</a>
                <?php if (isset($_SESSION['user'])): ?>
                    <a href="<?= self::e($basePath) ?>account.php">Account</a>
                    <a href="<?= self::e($basePath) ?>reservations.php">Reservations</a>
                    <?php if (($_SESSION['user']['role_name'] ?? '') === 'customer'): ?>
                        <a href="<?= self::e($basePath) ?>history.php">Booking history</a>
                    <?php endif; ?>
                    <?php if (($_SESSION['user']['role_name'] ?? '') === 'staff'): ?>
                        <a href="<?= self::e($basePath) ?>staff/history.php">Booking history</a>
                    <?php endif; ?>
                    <?php if (in_array($_SESSION['user']['role_name'] ?? '', ['staff', 'manager'], true)): ?>
                        <a href="<?= self::e($basePath) ?>staff/index.php">Staff dashboard</a>
                        <a href="<?= self::e($basePath) ?>staff/bookings.php">Booking management</a>
                        <a href="<?= self::e($basePath) ?>staff/check-in.php">Check-in</a>
                        <a href="<?= self::e($basePath) ?>staff/sessions.php">Room sessions</a>
                        <a href="<?= self::e($basePath) ?>staff/room-conditions.php">Room care</a>
                        <a href="<?= self::e($basePath) ?>staff/extensions.php">Extensions</a>
                        <a href="<?= self::e($basePath) ?>staff/invoices.php">Invoices</a>
                        <a href="<?= self::e($basePath) ?>staff/payments.php">Payments</a>
                    <?php endif; ?>
                    <?php if (($_SESSION['user']['role_name'] ?? '') === 'manager'): ?>
                        <a href="<?= self::e($basePath) ?>manager/index.php">Manager</a>
                    <?php endif; ?>
                    <a href="<?= self::e($basePath) ?>logout.php">Logout</a>
                <?php else: ?>
                    <a href="<?= self::e($basePath) ?>login.php">Login</a>
                    <a href="<?= self::e($basePath) ?>register.php">Register</a>
                <?php endif; ?>
            </nav>
        </div>
    </header>

    <main class="container">
        <?= $body ?>
    </main>

    <footer class="site-footer">
        <div class="container">&copy; <?= date('Y') ?> <?= self::e(APP_NAME) ?></div>
    </footer>
</body>
</html>
        <?php
    }
}
