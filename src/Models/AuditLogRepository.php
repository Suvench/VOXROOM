<?php

declare(strict_types=1);

final class AuditLogRepository
{
    private const PAGE_SIZE = 50;

    public function __construct(private PDO $db)
    {
    }

    public static function record(
        PDO $db,
        ?int $userId,
        string $action,
        string $entity,
        ?int $entityId,
        string $details
    ): void {
        $statement = $db->prepare("
            INSERT INTO audit_logs (user_id, action, entity, entity_id, details)
            VALUES (:user_id, :action, :entity, :entity_id, :details)
        ");
        $statement->execute([
            'user_id' => $userId,
            'action' => substr($action, 0, 60),
            'entity' => substr($entity, 0, 40),
            'entity_id' => $entityId,
            'details' => $details,
        ]);
    }

    public function search(array $filters): array
    {
        $conditions = [];
        $parameters = [];

        if ($filters['user'] !== '') {
            $userPattern = '%' . $filters['user'] . '%';
            $userCondition = '(u.full_name LIKE :user_name OR u.email LIKE :user_email';
            $parameters['user_name'] = $userPattern;
            $parameters['user_email'] = $userPattern;
            if (strcasecmp($filters['user'], 'system') === 0) {
                $userCondition .= ' OR a.user_id IS NULL';
            }
            $conditions[] = $userCondition . ')';
        }
        if ($filters['action'] !== '') {
            $conditions[] = 'a.action LIKE :action_filter';
            $parameters['action_filter'] = '%' . $filters['action'] . '%';
        }
        if ($filters['entity'] !== '') {
            $conditions[] = 'a.entity = :entity_filter';
            $parameters['entity_filter'] = $filters['entity'];
        }
        if ($filters['from'] !== '') {
            $conditions[] = 'a.created_at >= :date_from';
            $parameters['date_from'] = $filters['from'] . ' 00:00:00';
        }
        if ($filters['to'] !== '') {
            $conditions[] = 'a.created_at < :date_to';
            $parameters['date_to'] = (new DateTimeImmutable($filters['to']))
                ->modify('+1 day')
                ->format('Y-m-d 00:00:00');
        }
        if ($filters['search'] !== '') {
            $pattern = '%' . $filters['search'] . '%';
            $conditions[] = '(
                a.action LIKE :search_action
                OR a.entity LIKE :search_entity
                OR CAST(a.entity_id AS CHAR) LIKE :search_record
                OR a.details LIKE :search_details
                OR u.full_name LIKE :search_user_name
                OR u.email LIKE :search_email
            )';
            $parameters += [
                'search_action' => $pattern,
                'search_entity' => $pattern,
                'search_record' => $pattern,
                'search_details' => $pattern,
                'search_user_name' => $pattern,
                'search_email' => $pattern,
            ];
        }

        $where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
        $from = ' FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id';
        $countQuery = $this->db->prepare('SELECT COUNT(*)' . $from . $where);
        $countQuery->execute($parameters);
        $total = (int) $countQuery->fetchColumn();
        $totalPages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min(max(1, (int) $filters['page']), $totalPages);
        $offset = ($page - 1) * self::PAGE_SIZE;

        $entryQuery = $this->db->prepare("
            SELECT a.id, a.user_id, a.action, a.entity, a.entity_id, a.details, a.created_at,
                   u.full_name AS user_name, u.email AS user_email
            " . $from . $where . "
            ORDER BY a.created_at DESC, a.id DESC
            LIMIT " . self::PAGE_SIZE . " OFFSET {$offset}
        ");
        $entryQuery->execute($parameters);

        return [
            'entries' => $entryQuery->fetchAll(),
            'total' => $total,
            'page' => $page,
            'page_size' => self::PAGE_SIZE,
            'total_pages' => $totalPages,
        ];
    }

    public function entities(): array
    {
        return $this->db->query('SELECT DISTINCT entity FROM audit_logs ORDER BY entity')->fetchAll(PDO::FETCH_COLUMN);
    }
}
