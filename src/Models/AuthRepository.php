<?php

declare(strict_types=1);

final class AuthRepository
{
    public function __construct(private PDO $db)
    {
    }

    public function findByEmail(string $email): ?array
    {
        $statement = $this->db->prepare("
            SELECT u.id, u.role_id, u.email, u.password_hash, u.full_name,
                   u.status, r.name AS role_name
            FROM users u
            INNER JOIN roles r ON r.id = u.role_id
            WHERE u.email = :email
        ");
        $statement->execute(['email' => $email]);

        $user = $statement->fetch();
        return $user ?: null;
    }

    public function createCustomer(string $fullName, string $email, string $passwordHash, ?string $phone): int
    {
        $this->db->beginTransaction();

        try {
            $role = $this->db->prepare("SELECT id FROM roles WHERE name = 'customer'");
            $role->execute();
            $roleId = $role->fetchColumn();

            if ($roleId === false) {
                throw new RuntimeException('The customer role is missing.');
            }

            $insertUser = $this->db->prepare("
                INSERT INTO users (role_id, email, password_hash, full_name, status)
                VALUES (:role_id, :email, :password_hash, :full_name, 'active')
            ");
            $insertUser->execute([
                'role_id' => (int) $roleId,
                'email' => $email,
                'password_hash' => $passwordHash,
                'full_name' => $fullName,
            ]);

            $userId = (int) $this->db->lastInsertId();

            $insertCustomer = $this->db->prepare("
                INSERT INTO customers (user_id, full_name, phone, email)
                VALUES (:user_id, :full_name, :phone, :email)
            ");
            $insertCustomer->execute([
                'user_id' => $userId,
                'full_name' => $fullName,
                'phone' => $phone,
                'email' => $email,
            ]);

            $this->db->commit();
            return $userId;
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }
}
