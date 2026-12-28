<?php

declare(strict_types=1);

require_once __DIR__ . '/../Models/AuditLogRepository.php';

final class ManagerAccess
{
    private const PERMISSIONS = [
        'manager.dashboard.view' => 'View operational dashboard',
        'manager.staff.manage' => 'Manage staff accounts',
        'manager.customers.manage' => 'Manage customer records',
        'manager.rooms.manage' => 'Manage rooms and room catalog',
        'manager.packages.manage' => 'Manage room packages and rates',
        'manager.policies.manage' => 'Manage operating hours and policies',
        'manager.bookings.view' => 'View all bookings',
        'manager.sessions.view' => 'Monitor room sessions and conditions',
        'manager.billing.view' => 'View payments and invoices',
        'manager.permissions.manage' => 'Manage role permissions',
        'manager.audit.view' => 'View operational audit logs',
    ];

    public static function requireManager(PDO $db, string $permission, string $loginUrl = '../login.php'): void
    {
        $roleStatement = $db->prepare("
            SELECT r.id, r.name
            FROM users u
            INNER JOIN roles r ON r.id = u.role_id
            WHERE u.id = :user_id AND u.status = 'active'
        ");
        $roleStatement->execute(['user_id' => (int) ($_SESSION['user']['id'] ?? 0)]);
        $role = $roleStatement->fetch();

        if (!$role || $role['name'] !== 'manager') {
            unset($_SESSION['user']);
            $_SESSION['auth_redirect'] = '/manager/index.php';
            header('Location: ' . $loginUrl);
            exit;
        }

        $_SESSION['user']['role_name'] = 'manager';
        $_SESSION['user']['role_id'] = (int) $role['id'];
        self::initializePermissionCatalog($db, (int) $role['id']);

        if (!self::can($db, (int) $role['id'], $permission)) {
            http_response_code(403);
            echo 'You do not have permission to access this manager feature.';
            exit;
        }
    }

    public static function can(PDO $db, int $roleId, string $permission): bool
    {
        $statement = $db->prepare("
            SELECT COUNT(*)
            FROM role_permissions rp
            INNER JOIN permissions p ON p.id = rp.permission_id
            WHERE rp.role_id = :role_id AND p.code = :code
        ");
        $statement->execute([
            'role_id' => $roleId,
            'code' => $permission,
        ]);

        return (int) $statement->fetchColumn() > 0;
    }

    public static function recordAudit(
        PDO $db,
        int $userId,
        string $action,
        string $entity,
        ?int $entityId,
        string $details
    ): void {
        AuditLogRepository::record($db, $userId, $action, $entity, $entityId, $details);
    }

    public static function permissionCatalog(): array
    {
        return self::PERMISSIONS;
    }

    public static function setFlash(string $type, string $message): void
    {
        $_SESSION['manager_flash'] = [
            'type' => $type,
            'message' => $message,
        ];
    }

    public static function consumeFlash(): ?array
    {
        $flash = $_SESSION['manager_flash'] ?? null;
        unset($_SESSION['manager_flash']);

        return is_array($flash) ? $flash : null;
    }

    private static function initializePermissionCatalog(PDO $db, int $managerRoleId): void
    {
        $existing = (int) $db->query("SELECT COUNT(*) FROM permissions")->fetchColumn();
        $assignments = (int) $db->query("SELECT COUNT(*) FROM role_permissions")->fetchColumn();
        $bootstrapManager = $existing === 0 && $assignments === 0;

        $db->beginTransaction();
        try {
            $insert = $db->prepare("
                INSERT IGNORE INTO permissions (code, description)
                VALUES (:code, :description)
            ");
            foreach (self::PERMISSIONS as $code => $description) {
                $insert->execute(['code' => $code, 'description' => $description]);
            }

            if ($bootstrapManager) {
                $grant = $db->prepare("
                    INSERT IGNORE INTO role_permissions (role_id, permission_id)
                    SELECT :role_id, id FROM permissions WHERE code = :code
                ");
                foreach (array_keys(self::PERMISSIONS) as $code) {
                    $grant->execute(['role_id' => $managerRoleId, 'code' => $code]);
                }
                self::recordAudit(
                    $db,
                    (int) $_SESSION['user']['id'],
                    'permission_catalog_initialized',
                    'role',
                    $managerRoleId,
                    'Initialized built-in permissions and granted them to the manager role'
                );
            }
            $db->commit();
        } catch (Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }
    }
}
