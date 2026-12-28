<?php

declare(strict_types=1);

final class Auth
{
    public static function login(array $user): void
    {
        session_regenerate_id(true);
        $_SESSION['user'] = [
            'id' => (int) $user['id'],
            'role_id' => (int) $user['role_id'],
            'role_name' => $user['role_name'],
            'email' => $user['email'],
            'full_name' => $user['full_name'],
        ];
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    public static function check(): bool
    {
        return isset($_SESSION['user']['id'], $_SESSION['user']['role_name']);
    }

    public static function isCustomer(): bool
    {
        return self::check() && $_SESSION['user']['role_name'] === 'customer';
    }

    public static function isStaffOrManager(): bool
    {
        return self::check()
            && in_array($_SESSION['user']['role_name'], ['staff', 'manager'], true);
    }

    public static function logout(): void
    {
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => 'Lax',
            ]);
        }

        session_destroy();
    }

    public static function requireCustomer(PDO $db, string $loginUrl = 'login.php'): void
    {
        $authorized = false;

        if (self::check()) {
            $statement = $db->prepare("
                SELECT u.role_id, r.name AS role_name
                FROM users u
                INNER JOIN roles r ON r.id = u.role_id
                WHERE u.id = :user_id AND u.status = 'active'
            ");
            $statement->execute(['user_id' => (int) $_SESSION['user']['id']]);
            $user = $statement->fetch();
            $authorized = $user !== false && $user['role_name'] === 'customer';

            if ($authorized) {
                $_SESSION['user']['role_id'] = (int) $user['role_id'];
                $_SESSION['user']['role_name'] = $user['role_name'];
            }
        }

        if (!$authorized) {
            unset($_SESSION['user']);
            $_SESSION['auth_redirect'] = '/account.php';
            header('Location: ' . $loginUrl);
            exit;
        }
    }

    public static function requireStaff(PDO $db, string $loginUrl = '../login.php'): void
    {
        $authorized = false;
        if (self::check()) {
            $statement = $db->prepare("
                SELECT r.name
                FROM users u
                INNER JOIN roles r ON r.id = u.role_id
                WHERE u.id = :user_id AND u.status = 'active'
            ");
            $statement->execute(['user_id' => (int) $_SESSION['user']['id']]);
            $role = $statement->fetchColumn();
            $authorized = in_array($role, ['staff', 'manager'], true);

            if ($authorized) {
                $_SESSION['user']['role_name'] = $role;
            }
        }

        if (!$authorized) {
            unset($_SESSION['user']);
            $_SESSION['auth_redirect'] = '/staff/bookings.php';
            header('Location: ' . $loginUrl);
            exit;
        }
    }

    public static function csrfToken(): string
    {
        return (string) ($_SESSION['csrf_token'] ?? '');
    }

    public static function verifyCsrf(?string $token): bool
    {
        return is_string($token)
            && $token !== ''
            && hash_equals(self::csrfToken(), $token);
    }
}
