<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/database.php';

function prompt(string $label): string
{
    fwrite(STDOUT, $label);
    return trim((string) fgets(STDIN));
}

$name = prompt('Manager full name: ');
$email = strtolower(prompt('Manager email: '));
$password = prompt('Manager password (at least 12 characters): ');

if ($name === '' || mb_strlen($name) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 150) {
    fwrite(STDERR, "Invalid manager name or email.\n");
    exit(1);
}
if (strlen($password) < 12) {
    fwrite(STDERR, "Manager password must contain at least 12 characters.\n");
    exit(1);
}

$db = databaseConnection();
$role = $db->prepare("SELECT id FROM roles WHERE name='manager'");
$role->execute();
$roleId = $role->fetchColumn();
if ($roleId === false) {
    fwrite(STDERR, "The existing manager role was not found.\n");
    exit(1);
}

try {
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
    $userId = (int) $db->lastInsertId();

    $audit = $db->prepare("
        INSERT INTO audit_logs (user_id,action,entity,entity_id,details)
        VALUES (:user_id,'manager_account_created','user',:entity_id,'Initial manager account provisioned through CLI')
    ");
    $audit->execute(['user_id' => $userId, 'entity_id' => $userId]);
    $db->commit();
    fwrite(STDOUT, "Manager account created. Sign in through the public login page.\n");
} catch (PDOException $exception) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    if ($exception->getCode() === '23000') {
        fwrite(STDERR, "An account with that email already exists.\n");
        exit(1);
    }
    throw $exception;
}
