<?php

declare(strict_types=1);

final class RoomRepository
{
    public function __construct(private PDO $db)
    {
    }

    public function findAll(?string $category = null, ?string $search = null): array
    {
        $sql = "
            SELECT r.*,
                   c.name AS category_name,
                   f.name AS floor_name,
                   ri.file_path AS primary_image,
                   GROUP_CONCAT(DISTINCT a.name ORDER BY a.name SEPARATOR '|') AS amenities
            FROM rooms r
            INNER JOIN room_categories c ON c.id = r.category_id
            INNER JOIN floors f ON f.id = r.floor_id
            LEFT JOIN room_images ri ON ri.room_id = r.id AND ri.is_primary = 1
            LEFT JOIN room_amenities ra ON ra.room_id = r.id
            LEFT JOIN amenities a ON a.id = ra.amenity_id
            WHERE r.is_active = 1
        ";
        $params = [];

        if ($category !== null && $category !== '') {
            $sql .= " AND c.name = :category";
            $params['category'] = $category;
        }

        if ($search !== null && trim($search) !== '') {
            $sql .= " AND (r.code LIKE :search OR r.name LIKE :search OR r.description LIKE :search)";
            $params['search'] = '%' . trim($search) . '%';
        }

        $sql .= " GROUP BY r.id ORDER BY r.hourly_rate ASC, r.name ASC";

        $statement = $this->db->prepare($sql);
        $statement->execute($params);

        return $statement->fetchAll();
    }

    public function findById(int $id): ?array
    {
        $statement = $this->db->prepare("
            SELECT r.*, c.name AS category_name, f.name AS floor_name
            FROM rooms r
            INNER JOIN room_categories c ON c.id = r.category_id
            INNER JOIN floors f ON f.id = r.floor_id
            WHERE r.id = :id AND r.is_active = 1
        ");
        $statement->execute(['id' => $id]);
        $room = $statement->fetch();

        if (!$room) {
            return null;
        }

        $amenities = $this->db->prepare("
            SELECT a.id, a.name
            FROM room_amenities ra
            INNER JOIN amenities a ON a.id = ra.amenity_id
            WHERE ra.room_id = :room_id
            ORDER BY a.name
        ");
        $amenities->execute(['room_id' => $id]);
        $room['amenities'] = $amenities->fetchAll();

        $images = $this->db->prepare("
            SELECT id, file_path, is_primary
            FROM room_images
            WHERE room_id = :room_id
            ORDER BY is_primary DESC, id ASC
        ");
        $images->execute(['room_id' => $id]);
        $room['images'] = $images->fetchAll();

        return $room;
    }

    public function categories(): array
    {
        return $this->db->query("
            SELECT id, name
            FROM room_categories
            ORDER BY name
        ")->fetchAll();
    }

    public function isAvailable(int $roomId, DateTimeImmutable $start, DateTimeImmutable $end): bool
    {
        $roomQuery = $this->db->prepare("
            SELECT status, is_active FROM rooms WHERE id = :room_id
        ");
        $roomQuery->execute(['room_id' => $roomId]);
        $room = $roomQuery->fetch();
        if (!$room || !(int) $room['is_active'] || $room['status'] !== 'available') {
            return false;
        }

        $turnover = $this->db->query("
            SELECT value FROM settings WHERE name = 'turnover_minutes'
        ")->fetchColumn();
        $turnoverMinutes = is_numeric($turnover) ? (int) $turnover : 0;

        $availabilityStart = $start->modify("-{$turnoverMinutes} minutes");
        $availabilityEnd = $end->modify("+{$turnoverMinutes} minutes");

        $bookingConflict = $this->db->prepare("
            SELECT COUNT(*)
            FROM bookings
            WHERE room_id = :room_id
              AND status NOT IN ('rejected', 'cancelled', 'completed', 'no_show')
              AND start_at < :end_at
              AND end_at > :start_at
        ");
        $bookingConflict->execute([
            'room_id' => $roomId,
            'start_at' => $availabilityStart->format('Y-m-d H:i:s'),
            'end_at' => $availabilityEnd->format('Y-m-d H:i:s'),
        ]);

        if ((int) $bookingConflict->fetchColumn() > 0) {
            return false;
        }

        $sessionConflict = $this->db->prepare("
            SELECT COUNT(*)
            FROM room_sessions
            WHERE room_id = :room_id
              AND ended_at IS NULL
              AND (scheduled_end IS NULL OR scheduled_end > :check_start)
              AND checked_in_at < :check_end
        ");
        $sessionConflict->execute([
            'room_id' => $roomId,
            'check_start' => $availabilityStart->format('Y-m-d H:i:s'),
            'check_end' => $availabilityEnd->format('Y-m-d H:i:s'),
        ]);
        if ((int) $sessionConflict->fetchColumn() > 0) {
            return false;
        }

        $recentSessionConflict = $this->db->prepare("
            SELECT COUNT(*)
            FROM room_sessions
            WHERE room_id = :room_id
              AND ended_at IS NOT NULL
              AND ended_at > :check_start
              AND ended_at <= CURRENT_TIMESTAMP
        ");
        $recentSessionConflict->execute([
            'room_id' => $roomId,
            'check_start' => $availabilityStart->format('Y-m-d H:i:s'),
        ]);
        if ((int) $recentSessionConflict->fetchColumn() > 0) {
            return false;
        }

        $maintenanceConflict = $this->db->prepare("
            SELECT COUNT(*)
            FROM maintenance
            WHERE room_id = :room_id
              AND status IN ('scheduled', 'ongoing')
              AND start_at < :end_at
              AND (end_at IS NULL OR end_at > :start_at)
        ");
        $maintenanceConflict->execute([
            'room_id' => $roomId,
            'start_at' => $availabilityStart->format('Y-m-d H:i:s'),
            'end_at' => $availabilityEnd->format('Y-m-d H:i:s'),
        ]);

        return (int) $maintenanceConflict->fetchColumn() === 0;
    }

    public function operatingHours(DateTimeImmutable $date): ?array
    {
        $statement = $this->db->prepare("
            SELECT day_of_week, open_time, close_time, is_closed
            FROM operating_hours
            WHERE day_of_week = :day
        ");
        $statement->execute(['day' => (int) $date->format('w')]);
        $row = $statement->fetch();

        return $row ?: null;
    }

    public function isWithinOperatingHours(DateTimeImmutable $start, DateTimeImmutable $end): bool
    {
        $hours = $this->operatingHours($start);
        if (!$hours || (int) $hours['is_closed'] === 1) {
            return false;
        }

        $open = $start->setTime(
            (int) substr($hours['open_time'], 0, 2),
            (int) substr($hours['open_time'], 3, 2)
        );
        $closeHour = (int) substr($hours['close_time'], 0, 2);
        $closeMinute = (int) substr($hours['close_time'], 3, 2);
        $close = $start->setTime($closeHour, $closeMinute);

        if ($close <= $open) {
            $close = $close->modify('+1 day');
        }

        return $start >= $open && $end <= $close;
    }
}
