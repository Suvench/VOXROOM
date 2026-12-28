<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../src/Support/Auth.php';
require_once __DIR__ . '/../src/Models/AuditLogRepository.php';

if (Auth::check()) {
    $userId = (int) $_SESSION['user']['id'];
    if ($userId > 0) {
        try {
            AuditLogRepository::record(
                databaseConnection(),
                $userId,
                'logout',
                'authentication',
                $userId,
                'User logged out.'
            );
        } catch (PDOException $exception) {
            error_log('Unable to record logout audit event: ' . $exception->getMessage());
        }
    }
}
Auth::logout();
header('Location: index.php');
exit;
