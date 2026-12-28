<?php

declare(strict_types=1);

final class ManagerView
{
    private const LINKS = [
        'Dashboard' => ['index.php', 'manager.dashboard.view'],
        'Reports' => ['reports.php', 'manager.dashboard.view'],
        'Staff accounts' => ['staff.php', 'manager.staff.manage'],
        'Customers' => ['customers.php', 'manager.customers.manage'],
        'Rooms & catalog' => ['rooms.php', 'manager.rooms.manage'],
        'Packages' => ['packages.php', 'manager.packages.manage'],
        'System configuration' => ['policies.php', 'manager.policies.manage'],
        'Bookings' => ['bookings.php', 'manager.bookings.view'],
        'Booking history' => ['history.php', 'manager.bookings.view'],
        'Sessions & conditions' => ['sessions.php', 'manager.sessions.view'],
        'Payments & invoices' => ['billing.php', 'manager.billing.view'],
        'Role permissions' => ['permissions.php', 'manager.permissions.manage'],
        'Audit history' => ['audit.php', 'manager.audit.view'],
    ];

    public static function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    public static function layout(PDO $db, string $title, string $body): void
    {
        $roleId = (int) ($_SESSION['user']['role_id'] ?? 0);
        ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= self::e($title) ?> | <?= self::e(APP_NAME) ?> Manager</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <script src="../assets/js/manager.js" defer></script>
</head>
<body class="manager-body">
    <header class="site-header manager-header">
        <div class="container header-inner">
            <a class="brand" href="index.php"><?= self::e(APP_NAME) ?> <span>MANAGER</span></a>
            <div class="manager-user">
                <span><?= self::e($_SESSION['user']['full_name'] ?? 'Manager') ?></span>
                <a href="../logout.php">Log out</a>
            </div>
        </div>
    </header>
    <div class="manager-shell">
        <aside class="manager-sidebar" aria-label="Manager navigation">
            <p class="eyebrow">Administration</p>
            <nav>
                <?php foreach (self::LINKS as $label => [$href, $permission]): ?>
                    <?php if (ManagerAccess::can($db, $roleId, $permission)): ?>
                        <a href="<?= self::e($href) ?>"><?= self::e($label) ?></a>
                    <?php endif; ?>
                <?php endforeach; ?>
            </nav>
            <a class="public-link" href="../index.php">Public website</a>
        </aside>
        <main class="manager-main">
            <?= $body ?>
        </main>
    </div>
</body>
</html>
        <?php
    }
}
