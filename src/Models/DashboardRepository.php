<?php

declare(strict_types=1);

final class DashboardRepository
{
    public function __construct(private PDO $db)
    {
    }

    public function customerReservations(
        int $userId,
        ?DateTimeImmutable $historyStart = null,
        ?DateTimeImmutable $historyEnd = null
    ): array {
        $customerQuery = $this->db->prepare("
            SELECT id, full_name, email
            FROM customers
            WHERE user_id = :user_id
        ");
        $customerQuery->execute(['user_id' => $userId]);
        $customer = $customerQuery->fetch();
        if (!$customer) {
            throw new DomainException('No customer profile is linked to this account.');
        }

        $upcomingQuery = $this->db->prepare("
            SELECT b.id, b.reference, b.start_at, b.end_at, b.guest_count, b.status,
                   r.name AS room_name, r.code AS room_code
            FROM bookings b
            INNER JOIN rooms r ON r.id = b.room_id
            WHERE b.customer_id = :customer_id
              AND b.status IN ('pending', 'confirmed', 'checked_in')
              AND b.end_at >= CURRENT_TIMESTAMP
            ORDER BY b.start_at, b.id
            LIMIT 10
        ");
        $upcomingQuery->execute(['customer_id' => (int) $customer['id']]);

        $historySql = "
            SELECT b.id, b.reference, b.start_at, b.end_at, b.guest_count, b.status,
                   r.name AS room_name, r.code AS room_code
            FROM bookings b
            INNER JOIN rooms r ON r.id = b.room_id
            WHERE b.customer_id = :customer_id
        ";
        $historyParams = ['customer_id' => (int) $customer['id']];
        if ($historyStart !== null) {
            $historySql .= ' AND b.start_at >= :history_start';
            $historyParams['history_start'] = $historyStart->format('Y-m-d 00:00:00');
        }
        if ($historyEnd !== null) {
            $historySql .= ' AND b.start_at < :history_end';
            $historyParams['history_end'] = $historyEnd->modify('+1 day')->format('Y-m-d 00:00:00');
        }
        $historySql .= ' ORDER BY b.start_at DESC, b.id DESC LIMIT 50';
        $historyQuery = $this->db->prepare($historySql);
        $historyQuery->execute($historyParams);

        return [
            'customer' => $customer,
            'upcoming' => $upcomingQuery->fetchAll(),
            'history' => $historyQuery->fetchAll(),
        ];
    }

    public function staffOverview(DateTimeImmutable $date): array
    {
        $dayStart = $date->setTime(0, 0, 0);
        $dayEnd = $dayStart->modify('+1 day');
        $statsQuery = $this->db->prepare("
            SELECT
                (
                    SELECT COUNT(*) FROM bookings
                    WHERE start_at >= :today_start AND start_at < :today_end
                ) AS date_bookings,
                (
                    SELECT COUNT(*) FROM bookings WHERE status = 'pending'
                ) AS pending_bookings,
                (
                    SELECT COUNT(*) FROM room_sessions WHERE ended_at IS NULL
                ) AS active_sessions,
                (
                    SELECT COUNT(*) FROM rooms WHERE status = 'cleaning'
                ) AS rooms_cleaning,
                (
                    SELECT COUNT(*)
                    FROM rooms r
                    WHERE r.status = 'maintenance'
                       OR EXISTS (
                           SELECT 1 FROM maintenance m
                           WHERE m.room_id = r.id
                             AND m.status = 'ongoing'
                             AND m.start_at <= CURRENT_TIMESTAMP
                             AND (m.end_at IS NULL OR m.end_at > CURRENT_TIMESTAMP)
                       )
                ) AS rooms_maintenance
        ");
        $statsQuery->execute([
            'today_start' => $dayStart->format('Y-m-d H:i:s'),
            'today_end' => $dayEnd->format('Y-m-d H:i:s'),
        ]);
        $stats = $statsQuery->fetch();

        $bookingsQuery = $this->db->prepare("
            SELECT b.id, b.reference, b.start_at, b.end_at, b.status, b.source,
                   c.full_name AS customer_name, r.name AS room_name, r.code AS room_code
            FROM bookings b
            INNER JOIN customers c ON c.id = b.customer_id
            INNER JOIN rooms r ON r.id = b.room_id
            WHERE b.start_at >= :day_start AND b.start_at < :day_end
            ORDER BY b.start_at, b.id
            LIMIT 12
        ");
        $bookingsQuery->execute([
            'day_start' => $dayStart->format('Y-m-d H:i:s'),
            'day_end' => $dayEnd->format('Y-m-d H:i:s'),
        ]);

        $sessions = $this->db->query("
            SELECT rs.id, rs.checked_in_at, rs.scheduled_end, b.reference,
                   c.full_name AS customer_name, r.name AS room_name, r.code AS room_code
            FROM room_sessions rs
            INNER JOIN bookings b ON b.id = rs.booking_id
            INNER JOIN customers c ON c.id = b.customer_id
            INNER JOIN rooms r ON r.id = rs.room_id
            WHERE rs.ended_at IS NULL
            ORDER BY rs.checked_in_at
            LIMIT 12
        ")->fetchAll();

        $cleaningRooms = $this->db->query("
            SELECT r.id, r.name, r.code,
                   (
                       SELECT cl.started_at
                       FROM cleaning_logs cl
                       WHERE cl.room_id = r.id AND cl.finished_at IS NULL
                       ORDER BY cl.started_at DESC, cl.id DESC
                       LIMIT 1
                   ) AS cleaning_started_at
            FROM rooms r
            WHERE r.status = 'cleaning'
            ORDER BY r.name
            LIMIT 12
        ")->fetchAll();

        $maintenanceRooms = $this->db->query("
            SELECT r.id, r.name, r.code,
                   (
                       SELECT m.issue
                       FROM maintenance m
                       WHERE m.room_id = r.id
                         AND m.status = 'ongoing'
                         AND m.start_at <= CURRENT_TIMESTAMP
                         AND (m.end_at IS NULL OR m.end_at > CURRENT_TIMESTAMP)
                       ORDER BY m.start_at DESC, m.id DESC
                       LIMIT 1
                   ) AS maintenance_issue
            FROM rooms r
            WHERE r.status = 'maintenance'
               OR EXISTS (
                   SELECT 1 FROM maintenance m
                   WHERE m.room_id = r.id
                     AND m.status = 'ongoing'
                     AND m.start_at <= CURRENT_TIMESTAMP
                     AND (m.end_at IS NULL OR m.end_at > CURRENT_TIMESTAMP)
               )
            ORDER BY r.name
            LIMIT 12
        ")->fetchAll();

        return [
            'stats' => array_map('intval', $stats),
            'bookings' => $bookingsQuery->fetchAll(),
            'sessions' => $sessions,
            'cleaning_rooms' => $cleaningRooms,
            'maintenance_rooms' => $maintenanceRooms,
            'date' => $dayStart,
        ];
    }

    public function managerBookingStatistics(): array
    {
        $counts = [
            'pending' => 0,
            'confirmed' => 0,
            'checked_in' => 0,
            'completed' => 0,
            'rejected' => 0,
            'cancelled' => 0,
            'no_show' => 0,
        ];
        foreach ($this->db->query("
            SELECT status, COUNT(*) AS status_count
            FROM bookings
            GROUP BY status
        ")->fetchAll() as $row) {
            if (array_key_exists($row['status'], $counts)) {
                $counts[$row['status']] = (int) $row['status_count'];
            }
        }

        return [
            'total' => array_sum($counts),
            'by_status' => $counts,
        ];
    }

    public function bookingsForDate(DateTimeImmutable $date): int
    {
        $start = $date->setTime(0, 0, 0);
        $query = $this->db->prepare("
            SELECT COUNT(*)
            FROM bookings
            WHERE start_at >= :day_start AND start_at < :day_end
        ");
        $query->execute([
            'day_start' => $start->format('Y-m-d H:i:s'),
            'day_end' => $start->modify('+1 day')->format('Y-m-d H:i:s'),
        ]);

        return (int) $query->fetchColumn();
    }

    public function revenue(DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        $query = $this->db->prepare("
            SELECT
                COALESCE(SUM(CASE WHEN type = 'refund' THEN 0.00 ELSE amount END), 0.00) AS collected,
                COALESCE(SUM(CASE WHEN type = 'refund' THEN amount ELSE 0.00 END), 0.00) AS refunded,
                COALESCE(SUM(CASE WHEN type = 'refund' THEN -amount ELSE amount END), 0.00) AS net_revenue
            FROM payments
            WHERE created_at >= :period_start AND created_at < :period_end
        ");
        $query->execute([
            'period_start' => $start->format('Y-m-d H:i:s'),
            'period_end' => $end->format('Y-m-d H:i:s'),
        ]);

        return $query->fetch();
    }

    public function roomOperations(): array
    {
        return $this->db->query("
            SELECT
                (SELECT COUNT(*) FROM room_sessions WHERE ended_at IS NULL) AS active_sessions,
                (SELECT COUNT(*) FROM rooms WHERE is_active = 1) AS active_rooms,
                (
                    SELECT COUNT(DISTINCT rs.room_id)
                    FROM room_sessions rs
                    INNER JOIN rooms r ON r.id = rs.room_id
                    WHERE rs.ended_at IS NULL AND r.is_active = 1
                ) AS occupied_rooms,
                (SELECT COUNT(*) FROM rooms WHERE status = 'cleaning') AS rooms_cleaning,
                (
                    SELECT COUNT(*)
                    FROM rooms r
                    WHERE r.status = 'maintenance'
                       OR EXISTS (
                           SELECT 1 FROM maintenance m
                           WHERE m.room_id = r.id
                             AND m.status = 'ongoing'
                             AND m.start_at <= CURRENT_TIMESTAMP
                             AND (m.end_at IS NULL OR m.end_at > CURRENT_TIMESTAMP)
                       )
                ) AS rooms_maintenance
        ")->fetch();
    }

    public function activeStaffCount(): int
    {
        return (int) $this->db->query("
            SELECT COUNT(*)
            FROM users u
            INNER JOIN roles r ON r.id = u.role_id
            WHERE r.name = 'staff' AND u.status = 'active'
        ")->fetchColumn();
    }

    public function customerCount(): int
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM customers')->fetchColumn();
    }

    public function pendingChangeRequestCount(): int
    {
        return (int) $this->db->query("
            SELECT COUNT(*) FROM booking_change_requests WHERE status = 'pending'
        ")->fetchColumn();
    }

    public function activeSessions(): array
    {
        return $this->db->query("
            SELECT rs.checked_in_at, rs.scheduled_end, b.reference,
                   c.full_name AS customer_name, r.name AS room_name, r.code AS room_code
            FROM room_sessions rs
            INNER JOIN bookings b ON b.id = rs.booking_id
            INNER JOIN customers c ON c.id = b.customer_id
            INNER JOIN rooms r ON r.id = rs.room_id
            WHERE rs.ended_at IS NULL
            ORDER BY rs.checked_in_at
            LIMIT 12
        ")->fetchAll();
    }

    public function roomsNeedingCleaning(): array
    {
        return $this->db->query("
            SELECT r.name, r.code,
                   (
                       SELECT cl.started_at
                       FROM cleaning_logs cl
                       WHERE cl.room_id = r.id AND cl.finished_at IS NULL
                       ORDER BY cl.started_at DESC, cl.id DESC
                       LIMIT 1
                   ) AS cleaning_started_at
            FROM rooms r
            WHERE r.status = 'cleaning'
            ORDER BY r.name
            LIMIT 12
        ")->fetchAll();
    }

    public function roomsUnderMaintenance(): array
    {
        return $this->db->query("
            SELECT r.name, r.code,
                   (
                       SELECT m.issue
                       FROM maintenance m
                       WHERE m.room_id = r.id
                         AND m.status = 'ongoing'
                         AND m.start_at <= CURRENT_TIMESTAMP
                         AND (m.end_at IS NULL OR m.end_at > CURRENT_TIMESTAMP)
                       ORDER BY m.start_at DESC, m.id DESC
                       LIMIT 1
                   ) AS maintenance_issue
            FROM rooms r
            WHERE r.status = 'maintenance'
               OR EXISTS (
                   SELECT 1 FROM maintenance m
                   WHERE m.room_id = r.id
                     AND m.status = 'ongoing'
                     AND m.start_at <= CURRENT_TIMESTAMP
                     AND (m.end_at IS NULL OR m.end_at > CURRENT_TIMESTAMP)
               )
            ORDER BY r.name
            LIMIT 12
        ")->fetchAll();
    }
}
