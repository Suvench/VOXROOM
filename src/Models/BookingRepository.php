<?php

declare(strict_types=1);

final class BookingRepository
{
    public function __construct(private PDO $db)
    {
    }

    public function customerIdForUser(int $userId): ?int
    {
        $statement = $this->db->prepare("
            SELECT id
            FROM customers
            WHERE user_id = :user_id
        ");
        $statement->execute(['user_id' => $userId]);
        $customerId = $statement->fetchColumn();

        return $customerId === false ? null : (int) $customerId;
    }

    public function findRoom(int $roomId): ?array
    {
        $statement = $this->db->prepare("
            SELECT r.*, c.name AS category_name, f.name AS floor_name
            FROM rooms r
            INNER JOIN room_categories c ON c.id = r.category_id
            INNER JOIN floors f ON f.id = r.floor_id
            WHERE r.id = :room_id AND r.is_active = 1
        ");
        $statement->execute(['room_id' => $roomId]);
        $room = $statement->fetch();

        if (!$room) {
            return null;
        }

        $amenities = $this->db->prepare("
            SELECT a.name
            FROM room_amenities ra
            INNER JOIN amenities a ON a.id = ra.amenity_id
            WHERE ra.room_id = :room_id
            ORDER BY a.name
        ");
        $amenities->execute(['room_id' => $roomId]);
        $room['amenities'] = $amenities->fetchAll();

        $packages = $this->db->prepare("
            SELECT id, name, duration_minutes, price
            FROM packages
            WHERE is_active = 1
              AND (category_id = :category_id OR category_id IS NULL)
            ORDER BY duration_minutes, name
        ");
        $packages->execute(['category_id' => (int) $room['category_id']]);
        $room['packages'] = $packages->fetchAll();

        return $room;
    }

    public function findPackage(int $packageId, int $categoryId): ?array
    {
        $statement = $this->db->prepare("
            SELECT id, name, duration_minutes, price
            FROM packages
            WHERE id = :package_id
              AND is_active = 1
              AND (category_id = :category_id OR category_id IS NULL)
        ");
        $statement->execute([
            'package_id' => $packageId,
            'category_id' => $categoryId,
        ]);
        $package = $statement->fetch();

        return $package ?: null;
    }

    public function isWithinOperatingHours(DateTimeImmutable $start, DateTimeImmutable $end): bool
    {
        $statement = $this->db->prepare("
            SELECT open_time, close_time, is_closed
            FROM operating_hours
            WHERE day_of_week = :day
        ");
        $statement->execute(['day' => (int) $start->format('w')]);
        $hours = $statement->fetch();

        if (!$hours || (int) $hours['is_closed'] === 1) {
            return false;
        }

        $open = $start->setTime(
            (int) substr($hours['open_time'], 0, 2),
            (int) substr($hours['open_time'], 3, 2)
        );
        $close = $start->setTime(
            (int) substr($hours['close_time'], 0, 2),
            (int) substr($hours['close_time'], 3, 2)
        );

        if ($close <= $open) {
            $close = $close->modify('+1 day');
        }

        if ($start < $open || $end > $close) {
            return false;
        }

        if ($start->format('Y-m-d') !== $end->format('Y-m-d') && $end > $close) {
            return false;
        }

        return true;
    }

    public function turnoverMinutes(): int
    {
        $statement = $this->db->prepare("
            SELECT value FROM settings WHERE name = 'turnover_minutes'
        ");
        $statement->execute();
        $value = $statement->fetchColumn();

        return is_numeric($value) ? (int) $value : 0;
    }

    public function policyValue(string $name, string $default = '0'): string
    {
        $statement = $this->db->prepare("SELECT value FROM settings WHERE name=:name");
        $statement->execute(['name' => $name]);
        $value = $statement->fetchColumn();

        return $value === false ? $default : (string) $value;
    }

    public function maximumBookingDurationMinutes(): int
    {
        $value = filter_var($this->policyValue('max_booking_duration_minutes', '480'), FILTER_VALIDATE_INT);

        return $value !== false && $value >= 60 ? min($value, 1440) : 480;
    }

    public function availabilityConflict(
        int $roomId,
        DateTimeImmutable $start,
        DateTimeImmutable $end,
        ?int $ignoreBookingId = null
    ): ?string
    {
        $room = $this->db->prepare("
            SELECT status, is_active FROM rooms WHERE id = :room_id
        ");
        $room->execute(['room_id' => $roomId]);
        $roomData = $room->fetch();

        if (!$roomData || !(int) $roomData['is_active'] || $roomData['status'] !== 'available') {
            return 'This room is currently unavailable.';
        }

        $turnover = $this->turnoverMinutes();
        $checkStart = $start->modify("-{$turnover} minutes")->format('Y-m-d H:i:s');
        $checkEnd = $end->modify("+{$turnover} minutes")->format('Y-m-d H:i:s');

        $bookingSql = "
            SELECT COUNT(*)
            FROM bookings
            WHERE room_id = :room_id
              AND status IN ('pending', 'confirmed', 'checked_in')
              AND start_at < :check_end
              AND end_at > :check_start
        ";
        if ($ignoreBookingId !== null) {
            $bookingSql .= " AND id <> :ignore_booking_id";
        }
        $bookingConflict = $this->db->prepare($bookingSql);
        $bookingParams = [
            'room_id' => $roomId,
            'check_start' => $checkStart,
            'check_end' => $checkEnd,
        ];
        if ($ignoreBookingId !== null) {
            $bookingParams['ignore_booking_id'] = $ignoreBookingId;
        }
        $bookingConflict->execute($bookingParams);

        if ((int) $bookingConflict->fetchColumn() > 0) {
            return 'This room already has a reservation for the selected time.';
        }

        $sessionConflict = $this->db->prepare("
            SELECT COUNT(*)
            FROM room_sessions
            WHERE room_id = :room_id
              AND ended_at IS NULL
              AND (
                  scheduled_end IS NULL
                  OR scheduled_end > :check_start
              )
              AND checked_in_at < :check_end
        ");
        $sessionConflict->execute([
            'room_id' => $roomId,
            'check_start' => $checkStart,
            'check_end' => $checkEnd,
        ]);

        if ((int) $sessionConflict->fetchColumn() > 0) {
            return 'This room has an active session during the selected time.';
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
            'check_start' => $checkStart,
        ]);
        if ((int) $recentSessionConflict->fetchColumn() > 0) {
            return 'This room is still within its turnover period.';
        }

        $maintenanceConflict = $this->db->prepare("
            SELECT COUNT(*)
            FROM maintenance
            WHERE room_id = :room_id
              AND status IN ('scheduled', 'ongoing')
              AND start_at < :check_end
              AND (end_at IS NULL OR end_at > :check_start)
        ");
        $maintenanceConflict->execute([
            'room_id' => $roomId,
            'check_start' => $checkStart,
            'check_end' => $checkEnd,
        ]);

        if ((int) $maintenanceConflict->fetchColumn() > 0) {
            return 'This room is unavailable due to maintenance.';
        }

        return null;
    }

    public function createBooking(
        int $customerId,
        int $userId,
        int $roomId,
        ?int $packageId,
        DateTimeImmutable $start,
        DateTimeImmutable $end,
        int $guestCount,
        float $quotedRate
    ): array {
        $this->db->beginTransaction();

        try {
            $roomLock = $this->db->prepare("
                SELECT id FROM rooms WHERE id = :room_id FOR UPDATE
            ");
            $roomLock->execute(['room_id' => $roomId]);

            $conflict = $this->availabilityConflict($roomId, $start, $end);
            if ($conflict !== null) {
                throw new DomainException($conflict);
            }

            $reference = $this->generateReference();
            $depositRequired = $this->policyValue('default_deposit_amount', '0.00');
            $statement = $this->db->prepare("
                INSERT INTO bookings (
                    reference, customer_id, room_id, package_id, created_by, source,
                    start_at, end_at, guest_count, quoted_rate, deposit_required, status
                ) VALUES (
                    :reference, :customer_id, :room_id, :package_id, :created_by, 'online',
                    :start_at, :end_at, :guest_count, :quoted_rate, :deposit_required, 'pending'
                )
            ");
            $statement->execute([
                'reference' => $reference,
                'customer_id' => $customerId,
                'room_id' => $roomId,
                'package_id' => $packageId,
                'created_by' => $userId,
                'start_at' => $start->format('Y-m-d H:i:s'),
                'end_at' => $end->format('Y-m-d H:i:s'),
                'guest_count' => $guestCount,
                'quoted_rate' => number_format($quotedRate, 2, '.', ''),
                'deposit_required' => $depositRequired,
            ]);

            $bookingId = (int) $this->db->lastInsertId();

            $history = $this->db->prepare("
                INSERT INTO booking_status_history (
                    booking_id, status, reason, changed_by
                ) VALUES (
                    :booking_id, 'pending', 'Online reservation submitted', :changed_by
                )
            ");
            $history->execute([
                'booking_id' => $bookingId,
                'changed_by' => $userId,
            ]);

            $this->db->commit();
            return ['id' => $bookingId, 'reference' => $reference];
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    public function generateReference(): string
    {
        do {
            $reference = 'KTV-' . strtoupper(substr(bin2hex(random_bytes(6)), 0, 12));
            $statement = $this->db->prepare("
                SELECT COUNT(*) FROM bookings WHERE reference = :reference
            ");
            $statement->execute(['reference' => $reference]);
        } while ((int) $statement->fetchColumn() > 0);

        return $reference;
    }

    public function bookingsForCustomer(int $customerId): array
    {
        $statement = $this->db->prepare("
            SELECT b.*, r.code AS room_code, r.name AS room_name,
                   c.name AS category_name, p.name AS package_name
            FROM bookings b
            INNER JOIN rooms r ON r.id = b.room_id
            INNER JOIN room_categories c ON c.id = r.category_id
            LEFT JOIN packages p ON p.id = b.package_id
            WHERE b.customer_id = :customer_id
            ORDER BY b.start_at DESC, b.id DESC
        ");
        $statement->execute(['customer_id' => $customerId]);

        return $statement->fetchAll();
    }

    public function findOwnedBooking(int $bookingId, int $customerId): ?array
    {
        $statement = $this->db->prepare("
            SELECT b.*, r.code AS room_code, r.name AS room_name, r.capacity,
                   c.name AS category_name, p.name AS package_name
            FROM bookings b
            INNER JOIN rooms r ON r.id = b.room_id
            INNER JOIN room_categories c ON c.id = r.category_id
            LEFT JOIN packages p ON p.id = b.package_id
            WHERE b.id = :booking_id AND b.customer_id = :customer_id
        ");
        $statement->execute([
            'booking_id' => $bookingId,
            'customer_id' => $customerId,
        ]);
        $booking = $statement->fetch();

        return $booking ?: null;
    }

    public function hasPendingChangeRequest(int $bookingId, string $prefix): bool
    {
        $statement = $this->db->prepare("
            SELECT COUNT(*)
            FROM booking_change_requests
            WHERE booking_id = :booking_id
              AND status = 'pending'
              AND details LIKE :prefix
        ");
        $statement->execute([
            'booking_id' => $bookingId,
            'prefix' => $prefix . '%',
        ]);

        return (int) $statement->fetchColumn() > 0;
    }

    public function createChangeRequest(int $bookingId, string $details): void
    {
        $statement = $this->db->prepare("
            INSERT INTO booking_change_requests (booking_id, details, status)
            VALUES (:booking_id, :details, 'pending')
        ");
        $statement->execute([
            'booking_id' => $bookingId,
            'details' => $details,
        ]);
    }
}
