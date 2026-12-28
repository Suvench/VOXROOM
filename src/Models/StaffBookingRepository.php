<?php

declare(strict_types=1);

final class StaffBookingRepository
{
    private const BOOKING_STATUSES = [
        'pending',
        'confirmed',
        'checked_in',
        'completed',
        'rejected',
        'cancelled',
        'no_show',
    ];

    public function __construct(private PDO $db)
    {
    }

    public function statistics(): array
    {
        $statement = $this->db->query("
            SELECT
                SUM(status = 'pending') AS pending,
                SUM(status = 'confirmed') AS confirmed,
                SUM(DATE(start_at) = CURRENT_DATE()) AS today,
                SUM(status = 'cancelled') AS cancelled
            FROM bookings
        ");
        $stats = $statement->fetch() ?: [];

        return [
            'pending' => (int) ($stats['pending'] ?? 0),
            'confirmed' => (int) ($stats['confirmed'] ?? 0),
            'today' => (int) ($stats['today'] ?? 0),
            'cancelled' => (int) ($stats['cancelled'] ?? 0),
        ];
    }

    public function searchBookings(array $filters): array
    {
        $sql = "
            SELECT b.id, b.reference, b.start_at, b.end_at, b.guest_count,
                   b.source, b.status, c.full_name AS customer_name,
                   r.name AS room_name, r.code AS room_code
            FROM bookings b
            INNER JOIN customers c ON c.id = b.customer_id
            INNER JOIN rooms r ON r.id = b.room_id
            WHERE 1 = 1
        ";
        $params = [];

        if ($filters['reference'] !== '') {
            $sql .= " AND b.reference LIKE :reference";
            $params['reference'] = '%' . $filters['reference'] . '%';
        }
        if ($filters['customer'] !== '') {
            $sql .= " AND (c.full_name LIKE :customer_name OR c.email LIKE :customer_email OR c.phone LIKE :customer_phone)";
            $params['customer_name'] = '%' . $filters['customer'] . '%';
            $params['customer_email'] = '%' . $filters['customer'] . '%';
            $params['customer_phone'] = '%' . $filters['customer'] . '%';
        }
        if ($filters['date'] !== '') {
            $sql .= " AND DATE(b.start_at) = :booking_date";
            $params['booking_date'] = $filters['date'];
        }
        if (in_array($filters['source'], ['online', 'walk_in'], true)) {
            $sql .= " AND b.source = :source";
            $params['source'] = $filters['source'];
        }
        if (in_array($filters['status'], self::BOOKING_STATUSES, true)) {
            $sql .= " AND b.status = :status";
            $params['status'] = $filters['status'];
        }

        $sql .= " ORDER BY b.start_at DESC, b.id DESC LIMIT 300";
        $statement = $this->db->prepare($sql);
        $statement->execute($params);

        return $statement->fetchAll();
    }

    public function searchCheckInBookings(string $search): array
    {
        $sql = "
            SELECT b.id, b.reference, b.start_at, b.end_at, b.guest_count,
                   b.status, b.source,
                   (b.start_at <= CURRENT_TIMESTAMP AND b.end_at > CURRENT_TIMESTAMP) AS is_check_in_window,
                   c.full_name AS customer_name, c.email AS customer_email, c.phone AS customer_phone,
                   r.name AS room_name, r.code AS room_code
            FROM bookings b
            INNER JOIN customers c ON c.id = b.customer_id
            INNER JOIN rooms r ON r.id = b.room_id
            WHERE b.status = 'confirmed'
              AND DATE(b.start_at) = CURRENT_DATE()
        ";
        $params = [];
        $search = trim($search);
        if ($search !== '') {
            $sql .= " AND (b.reference LIKE :reference OR c.full_name LIKE :customer_name)";
            $params['reference'] = '%' . $search . '%';
            $params['customer_name'] = '%' . $search . '%';
        }

        $sql .= " ORDER BY b.start_at, b.id LIMIT 300";
        $statement = $this->db->prepare($sql);
        $statement->execute($params);

        return $statement->fetchAll();
    }

    public function checkInBooking(int $bookingId, int $staffId): void
    {
        if ($bookingId < 1 || $staffId < 1) {
            throw new InvalidArgumentException('A valid booking and staff account are required.');
        }

        $this->db->beginTransaction();
        try {
            $bookingQuery = $this->db->prepare("
                SELECT id, reference, room_id, start_at, end_at, status,
                       CURRENT_TIMESTAMP AS check_in_time,
                       (start_at <= CURRENT_TIMESTAMP AND end_at > CURRENT_TIMESTAMP) AS in_check_in_window
                FROM bookings
                WHERE id = :booking_id
                FOR UPDATE
            ");
            $bookingQuery->execute(['booking_id' => $bookingId]);
            $booking = $bookingQuery->fetch();
            if (!$booking) {
                throw new DomainException('Booking not found.');
            }
            if ($booking['status'] === 'checked_in') {
                throw new DomainException('This booking has already been checked in.');
            }
            if ($booking['status'] !== 'confirmed') {
                throw new DomainException('Only confirmed bookings can be checked in.');
            }
            if (!(int) $booking['in_check_in_window']) {
                throw new DomainException('Check-in is available only during the booking schedule.');
            }

            $roomQuery = $this->db->prepare("
                SELECT id, status, is_active
                FROM rooms
                WHERE id = :room_id
                FOR UPDATE
            ");
            $roomQuery->execute(['room_id' => (int) $booking['room_id']]);
            $room = $roomQuery->fetch();
            if (!$room || !(int) $room['is_active']) {
                throw new DomainException('The assigned room is inactive or unavailable.');
            }
            if ($room['status'] === 'maintenance') {
                throw new DomainException('The assigned room is under maintenance.');
            }
            if ($room['status'] === 'occupied') {
                throw new DomainException('The assigned room is already occupied.');
            }
            if ($room['status'] !== 'available') {
                throw new DomainException('The assigned room is not available for check-in.');
            }

            $sessionQuery = $this->db->prepare("
                SELECT booking_id
                FROM room_sessions
                WHERE room_id = :room_id AND ended_at IS NULL
                LIMIT 1
            ");
            $sessionQuery->execute(['room_id' => (int) $booking['room_id']]);
            if ($sessionQuery->fetchColumn() !== false) {
                throw new DomainException('The assigned room already has an active session.');
            }

            $turnoverQuery = $this->db->prepare("
                SELECT value FROM settings WHERE name = 'turnover_minutes'
            ");
            $turnoverQuery->execute();
            $turnoverValue = $turnoverQuery->fetchColumn();
            $turnoverMinutes = is_numeric($turnoverValue) ? max(0, (int) $turnoverValue) : 0;
            $turnoverCutoff = (new DateTimeImmutable('now'))
                ->modify("-{$turnoverMinutes} minutes")
                ->format('Y-m-d H:i:s');
            $recentSessionQuery = $this->db->prepare("
                SELECT COUNT(*)
                FROM room_sessions
                WHERE room_id = :room_id
                  AND ended_at IS NOT NULL
                  AND ended_at > :turnover_cutoff
            ");
            $recentSessionQuery->execute([
                'room_id' => (int) $booking['room_id'],
                'turnover_cutoff' => $turnoverCutoff,
            ]);
            if ((int) $recentSessionQuery->fetchColumn() > 0) {
                throw new DomainException('The room is still within its turnover period.');
            }

            $maintenanceQuery = $this->db->prepare("
                SELECT issue
                FROM maintenance
                WHERE room_id = :room_id
                  AND status IN ('scheduled', 'ongoing')
                  AND start_at < :booking_end
                  AND (end_at IS NULL OR end_at > :check_in_time)
                ORDER BY start_at
                LIMIT 1
            ");
            $maintenanceQuery->execute([
                'room_id' => (int) $booking['room_id'],
                'booking_end' => $booking['end_at'],
                'check_in_time' => $booking['check_in_time'],
            ]);
            if ($maintenanceQuery->fetchColumn() !== false) {
                throw new DomainException('The assigned room is under maintenance during this booking.');
            }

            $conflictQuery = $this->db->prepare("
                SELECT reference
                FROM bookings
                WHERE room_id = :room_id
                  AND id <> :booking_id
                  AND status IN ('pending', 'confirmed', 'checked_in')
                  AND start_at < :booking_end
                  AND end_at > :check_in_time
                LIMIT 1
            ");
            $conflictQuery->execute([
                'room_id' => (int) $booking['room_id'],
                'booking_id' => $bookingId,
                'booking_end' => $booking['end_at'],
                'check_in_time' => $booking['check_in_time'],
            ]);
            if ($conflictQuery->fetchColumn() !== false) {
                throw new DomainException('Another booking overlaps this room assignment.');
            }

            $sessionInsert = $this->db->prepare("
                INSERT INTO room_sessions (
                    booking_id, room_id, checked_in_at, scheduled_end, started_by
                ) VALUES (
                    :booking_id, :room_id, :checked_in_at, :scheduled_end, :started_by
                )
            ");
            try {
                $sessionInsert->execute([
                    'booking_id' => $bookingId,
                    'room_id' => (int) $booking['room_id'],
                    'checked_in_at' => $booking['check_in_time'],
                    'scheduled_end' => $booking['end_at'],
                    'started_by' => $staffId,
                ]);
            } catch (PDOException $exception) {
                if ($exception->getCode() === '23000') {
                    throw new DomainException('This booking or room already has an active session.');
                }
                throw $exception;
            }

            $roomUpdate = $this->db->prepare("
                UPDATE rooms
                SET status = 'occupied'
                WHERE id = :room_id AND status = 'available' AND is_active = 1
            ");
            $roomUpdate->execute(['room_id' => (int) $booking['room_id']]);
            if ($roomUpdate->rowCount() !== 1) {
                throw new DomainException('The assigned room is no longer available.');
            }

            $bookingUpdate = $this->db->prepare("
                UPDATE bookings
                SET status = 'checked_in'
                WHERE id = :booking_id AND status = 'confirmed'
            ");
            $bookingUpdate->execute(['booking_id' => $bookingId]);
            if ($bookingUpdate->rowCount() !== 1) {
                throw new DomainException('The booking status changed before check-in could be completed.');
            }

            $this->recordStatus(
                $bookingId,
                'checked_in',
                'Customer checked in and room assigned',
                $staffId
            );
            $this->recordAudit(
                $staffId,
                'booking_checked_in',
                'booking',
                $bookingId,
                'Checked in booking ' . $booking['reference'] . ' and assigned room ' . (int) $booking['room_id']
            );
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    public function findBooking(int $bookingId): ?array
    {
        $statement = $this->db->prepare("
            SELECT b.*, c.full_name AS customer_name, c.email AS customer_email,
                   c.phone AS customer_phone, r.name AS room_name, r.code AS room_code,
                   r.capacity AS room_capacity, cat.name AS category_name,
                   p.name AS package_name
            FROM bookings b
            INNER JOIN customers c ON c.id = b.customer_id
            INNER JOIN rooms r ON r.id = b.room_id
            INNER JOIN room_categories cat ON cat.id = r.category_id
            LEFT JOIN packages p ON p.id = b.package_id
            WHERE b.id = :booking_id
        ");
        $statement->execute(['booking_id' => $bookingId]);
        $booking = $statement->fetch();

        if (!$booking) {
            return null;
        }

        $history = $this->db->prepare("
            SELECT h.status, h.reason, h.created_at, u.full_name AS changed_by_name
            FROM booking_status_history h
            LEFT JOIN users u ON u.id = h.changed_by
            WHERE h.booking_id = :booking_id
            ORDER BY h.created_at DESC, h.id DESC
        ");
        $history->execute(['booking_id' => $bookingId]);
        $booking['history'] = $history->fetchAll();

        $requests = $this->db->prepare("
            SELECT cr.id, cr.details, cr.status, cr.created_at, cr.updated_at,
                   u.full_name AS handled_by_name
            FROM booking_change_requests cr
            LEFT JOIN users u ON u.id = cr.handled_by
            WHERE cr.booking_id = :booking_id
            ORDER BY cr.created_at DESC, cr.id DESC
        ");
        $requests->execute(['booking_id' => $bookingId]);
        $booking['requests'] = $requests->fetchAll();

        return $booking;
    }

    public function customers(string $query): array
    {
        if (trim($query) === '') {
            return [];
        }

        $statement = $this->db->prepare("
            SELECT id, full_name, email, phone
            FROM customers
            WHERE full_name LIKE :name_query OR email LIKE :email_query OR phone LIKE :phone_query
            ORDER BY full_name
            LIMIT 30
        ");
        $search = '%' . trim($query) . '%';
        $statement->execute([
            'name_query' => $search,
            'email_query' => $search,
            'phone_query' => $search,
        ]);

        return $statement->fetchAll();
    }

    public function customerById(int $customerId): ?array
    {
        $statement = $this->db->prepare("
            SELECT id, full_name, email, phone
            FROM customers
            WHERE id = :customer_id
        ");
        $statement->execute(['customer_id' => $customerId]);
        $customer = $statement->fetch();

        return $customer ?: null;
    }

    public function activeRooms(): array
    {
        return $this->db->query("
            SELECT r.id, r.code, r.name, r.capacity, r.hourly_rate,
                   cat.name AS category_name
            FROM rooms r
            INNER JOIN room_categories cat ON cat.id = r.category_id
            WHERE r.is_active = 1 AND r.status = 'available'
            ORDER BY r.name
        ")->fetchAll();
    }

    public function bookingConflicts(
        int $roomId,
        DateTimeImmutable $start,
        DateTimeImmutable $end,
        ?int $ignoreBookingId = null
    ): ?string {
        $roomStatement = $this->db->prepare("
            SELECT status, is_active FROM rooms WHERE id = :room_id
        ");
        $roomStatement->execute(['room_id' => $roomId]);
        $room = $roomStatement->fetch();

        if (!$room || !(int) $room['is_active'] || $room['status'] !== 'available') {
            return 'This room is unavailable. Only active rooms marked available can be booked.';
        }

        $turnoverQuery = $this->db->prepare("
            SELECT value FROM settings WHERE name = 'turnover_minutes'
        ");
        $turnoverQuery->execute();
        $turnoverValue = $turnoverQuery->fetchColumn();
        $turnoverMinutes = is_numeric($turnoverValue) ? (int) $turnoverValue : 0;
        $checkStart = $start->modify("-{$turnoverMinutes} minutes")->format('Y-m-d H:i:s');
        $checkEnd = $end->modify("+{$turnoverMinutes} minutes")->format('Y-m-d H:i:s');

        $bookingSql = "
            SELECT COUNT(*)
            FROM bookings
            WHERE room_id = :room_id
              AND status IN ('pending', 'confirmed', 'checked_in')
              AND start_at < :check_end
              AND end_at > :check_start
        ";
        $bookingParams = [
            'room_id' => $roomId,
            'check_start' => $checkStart,
            'check_end' => $checkEnd,
        ];
        if ($ignoreBookingId !== null) {
            $bookingSql .= " AND id <> :ignore_booking_id";
            $bookingParams['ignore_booking_id'] = $ignoreBookingId;
        }
        $bookingCheck = $this->db->prepare($bookingSql);
        $bookingCheck->execute($bookingParams);
        if ((int) $bookingCheck->fetchColumn() > 0) {
            return 'This room has an overlapping pending, confirmed, or active booking.';
        }

        $sessionCheck = $this->db->prepare("
            SELECT COUNT(*)
            FROM room_sessions
            WHERE room_id = :room_id
              AND ended_at IS NULL
              AND (scheduled_end IS NULL OR scheduled_end > :check_start)
              AND checked_in_at < :check_end
        ");
        $sessionCheck->execute([
            'room_id' => $roomId,
            'check_start' => $checkStart,
            'check_end' => $checkEnd,
        ]);
        if ((int) $sessionCheck->fetchColumn() > 0) {
            return 'This room has an active session during the selected time.';
        }

        $recentSessionCheck = $this->db->prepare("
            SELECT COUNT(*)
            FROM room_sessions
            WHERE room_id = :room_id
              AND ended_at IS NOT NULL
              AND ended_at > :check_start
              AND ended_at <= CURRENT_TIMESTAMP
        ");
        $recentSessionCheck->execute([
            'room_id' => $roomId,
            'check_start' => $checkStart,
        ]);
        if ((int) $recentSessionCheck->fetchColumn() > 0) {
            return 'This room is still within its turnover period.';
        }

        $maintenanceCheck = $this->db->prepare("
            SELECT COUNT(*)
            FROM maintenance
            WHERE room_id = :room_id
              AND status IN ('scheduled', 'ongoing')
              AND start_at < :check_end
              AND (end_at IS NULL OR end_at > :check_start)
        ");
        $maintenanceCheck->execute([
            'room_id' => $roomId,
            'check_start' => $checkStart,
            'check_end' => $checkEnd,
        ]);
        if ((int) $maintenanceCheck->fetchColumn() > 0) {
            return 'This room is unavailable due to maintenance.';
        }

        return null;
    }

    public function withinOperatingHours(DateTimeImmutable $start, DateTimeImmutable $end): bool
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

        $open = $start->setTime((int) substr($hours['open_time'], 0, 2), (int) substr($hours['open_time'], 3, 2));
        $close = $start->setTime((int) substr($hours['close_time'], 0, 2), (int) substr($hours['close_time'], 3, 2));
        if ($close <= $open) {
            $close = $close->modify('+1 day');
        }

        return $start >= $open && $end <= $close;
    }

    public function parseDateTime(string $date, string $time): ?DateTimeImmutable
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{2}:\d{2}$/', $time)) {
            return null;
        }

        $input = $date . ' ' . $time;
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $input);
        $errors = DateTimeImmutable::getLastErrors();

        if (
            $parsed === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $parsed->format('Y-m-d H:i') !== $input
        ) {
            return null;
        }

        return $parsed;
    }

    public function createWalkIn(
        int $customerId,
        int $roomId,
        DateTimeImmutable $start,
        DateTimeImmutable $end,
        int $guestCount,
        int $staffId
    ): array {
        $this->db->beginTransaction();

        try {
            $roomLock = $this->db->prepare("SELECT id FROM rooms WHERE id = :room_id FOR UPDATE");
            $roomLock->execute(['room_id' => $roomId]);
            $room = $this->db->prepare("
                SELECT capacity, hourly_rate FROM rooms
                WHERE id = :room_id AND is_active = 1 AND status = 'available'
            ");
            $room->execute(['room_id' => $roomId]);
            $roomData = $room->fetch();
            if (!$roomData) {
                throw new DomainException('This room is unavailable.');
            }
            if ($guestCount < 1 || $guestCount > (int) $roomData['capacity']) {
                throw new DomainException('Guest count exceeds room capacity or is invalid.');
            }
            $maxDuration = $this->settingInteger('max_booking_duration_minutes', 480, 60, 1440);
            if (($end->getTimestamp() - $start->getTimestamp()) / 60 > $maxDuration) {
                throw new DomainException('Booking duration exceeds the configured maximum of ' . $maxDuration . ' minutes.');
            }
            if ($start <= new DateTimeImmutable()) {
                throw new DomainException('Booking start time must be in the future.');
            }
            if (!$this->withinOperatingHours($start, $end)) {
                throw new DomainException('Booking is outside operating hours.');
            }
            $conflict = $this->bookingConflicts($roomId, $start, $end);
            if ($conflict !== null) {
                throw new DomainException($conflict);
            }

            $reference = $this->generateReference();
            $quotedRate = (float) $roomData['hourly_rate']
                * (($end->getTimestamp() - $start->getTimestamp()) / 3600);
            $depositRequired = $this->settingValue('default_deposit_amount', '0.00');
            $insert = $this->db->prepare("
                INSERT INTO bookings (
                    reference, customer_id, room_id, package_id, created_by, source,
                    start_at, end_at, guest_count, quoted_rate, deposit_required, status
                ) VALUES (
                    :reference, :customer_id, :room_id, NULL, :created_by, 'walk_in',
                    :start_at, :end_at, :guest_count, :quoted_rate, :deposit_required, 'confirmed'
                )
            ");
            $insert->execute([
                'reference' => $reference,
                'customer_id' => $customerId,
                'room_id' => $roomId,
                'created_by' => $staffId,
                'start_at' => $start->format('Y-m-d H:i:s'),
                'end_at' => $end->format('Y-m-d H:i:s'),
                'guest_count' => $guestCount,
                'quoted_rate' => number_format($quotedRate, 2, '.', ''),
                'deposit_required' => $depositRequired,
            ]);
            $bookingId = (int) $this->db->lastInsertId();

            $this->recordStatus($bookingId, 'confirmed', 'Walk-in booking created', $staffId);
            $this->recordAudit($staffId, 'walk_in_created', 'booking', $bookingId, 'Created walk-in booking ' . $reference);
            $this->db->commit();

            return ['id' => $bookingId, 'reference' => $reference];
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    public function updateBookingStatus(
        int $bookingId,
        string $newStatus,
        string $reason,
        int $staffId
    ): void {
        if (!in_array($newStatus, ['confirmed', 'rejected'], true)) {
            throw new InvalidArgumentException('Unsupported booking status transition.');
        }

        $this->db->beginTransaction();
        try {
            $booking = $this->lockBooking($bookingId);
            if (!$booking || $booking['status'] !== 'pending') {
                throw new DomainException('Only pending bookings can be confirmed or rejected.');
            }
            if ($newStatus === 'confirmed') {
                $start = new DateTimeImmutable($booking['start_at']);
                $end = new DateTimeImmutable($booking['end_at']);
                $roomLock = $this->db->prepare("SELECT id FROM rooms WHERE id = :room_id FOR UPDATE");
                $roomLock->execute(['room_id' => (int) $booking['room_id']]);
                if (($conflict = $this->bookingConflicts(
                    (int) $booking['room_id'],
                    $start,
                    $end,
                    $bookingId
                )) !== null) {
                    throw new DomainException($conflict);
                }
            }

            $update = $this->db->prepare("
                UPDATE bookings SET status = :status
                WHERE id = :booking_id AND status = 'pending'
            ");
            $update->execute(['status' => $newStatus, 'booking_id' => $bookingId]);
            if ($update->rowCount() !== 1) {
                throw new DomainException('Booking status has changed. Refresh and try again.');
            }

            $this->recordStatus($bookingId, $newStatus, $reason, $staffId);
            $this->recordAudit(
                $staffId,
                'booking_' . $newStatus,
                'booking',
                $bookingId,
                'Booking status changed to ' . $newStatus . '.'
            );
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    public function updateChangeRequest(
        int $requestId,
        int $expectedBookingId,
        string $decision,
        string $staffNote,
        int $staffId
    ): void {
        if (!in_array($decision, ['approved', 'rejected'], true)) {
            throw new InvalidArgumentException('Unsupported change request decision.');
        }

        $this->db->beginTransaction();
        try {
            $requestQuery = $this->db->prepare("
                SELECT cr.*, b.id AS booking_id, b.status AS booking_status,
                       b.room_id, b.start_at, b.end_at
                FROM booking_change_requests cr
                INNER JOIN bookings b ON b.id = cr.booking_id
                WHERE cr.id = :request_id AND cr.booking_id = :booking_id
                FOR UPDATE
            ");
            $requestQuery->execute([
                'request_id' => $requestId,
                'booking_id' => $expectedBookingId,
            ]);
            $request = $requestQuery->fetch();
            if (!$request || $request['status'] !== 'pending') {
                throw new DomainException('This change request is no longer pending.');
            }

            $requestType = str_starts_with($request['details'], 'Cancellation request:')
                ? 'cancellation'
                : (str_starts_with($request['details'], 'Reschedule request:') ? 'reschedule' : null);
            if ($requestType === null) {
                throw new DomainException('This request format is not supported by the staff workflow.');
            }
            if ($decision === 'approved' && $requestType === 'cancellation') {
                if (!in_array($request['booking_status'], ['pending', 'confirmed'], true)) {
                    throw new DomainException('This booking cannot be cancelled in its current status.');
                }
                $this->setBookingStatus((int) $request['booking_id'], 'cancelled');
                $this->recordStatus(
                    (int) $request['booking_id'],
                    'cancelled',
                    'Customer cancellation request approved',
                    $staffId
                );
            } elseif ($decision === 'approved' && $requestType === 'reschedule') {
                if (!in_array($request['booking_status'], ['pending', 'confirmed'], true)) {
                    throw new DomainException('This booking cannot be rescheduled in its current status.');
                }
                if (!preg_match(
                    '/^Reschedule request: (\d{4}-\d{2}-\d{2} \d{2}:\d{2}) to (\d{4}-\d{2}-\d{2} \d{2}:\d{2})$/',
                    $request['details'],
                    $matches
                )) {
                    throw new DomainException('The reschedule request has invalid date information.');
                }
                [$startDate, $startTime] = explode(' ', $matches[1], 2);
                [$endDate, $endTime] = explode(' ', $matches[2], 2);
                $start = $this->parseDateTime($startDate, $startTime);
                $end = $this->parseDateTime($endDate, $endTime);
                if ($start === null || $end === null) {
                    throw new DomainException('The reschedule request has invalid date information.');
                }
                if ($start <= new DateTimeImmutable() || !$this->withinOperatingHours($start, $end)) {
                    throw new DomainException('The proposed reschedule is no longer valid for operating hours.');
                }
                $roomLock = $this->db->prepare("SELECT id FROM rooms WHERE id = :room_id FOR UPDATE");
                $roomLock->execute(['room_id' => (int) $request['room_id']]);
                if (($conflict = $this->bookingConflicts(
                    (int) $request['room_id'],
                    $start,
                    $end,
                    (int) $request['booking_id']
                )) !== null) {
                    throw new DomainException($conflict);
                }
                $updateBooking = $this->db->prepare("
                    UPDATE bookings SET start_at = :start_at, end_at = :end_at
                    WHERE id = :booking_id
                ");
                $updateBooking->execute([
                    'start_at' => $start->format('Y-m-d H:i:s'),
                    'end_at' => $end->format('Y-m-d H:i:s'),
                    'booking_id' => (int) $request['booking_id'],
                ]);
                $this->recordStatus(
                    (int) $request['booking_id'],
                    $request['booking_status'],
                    'Reschedule request approved: ' . $start->format('Y-m-d H:i') . ' to ' . $end->format('Y-m-d H:i'),
                    $staffId
                );
            }

            $updateRequest = $this->db->prepare("
                UPDATE booking_change_requests
                SET status = :status, handled_by = :handled_by
                WHERE id = :request_id AND status = 'pending'
            ");
            $updateRequest->execute([
                'status' => $decision,
                'handled_by' => $staffId,
                'request_id' => $requestId,
            ]);
            if ($updateRequest->rowCount() !== 1) {
                throw new DomainException('Change request has already been processed.');
            }

            $action = $requestType . '_request_' . $decision;
            $this->recordAudit(
                $staffId,
                $action,
                'booking',
                (int) $request['booking_id'],
                'Booking change request #' . $requestId . ' ' . $decision . '.'
            );
            $this->db->commit();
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
            $check = $this->db->prepare("SELECT COUNT(*) FROM bookings WHERE reference = :reference");
            $check->execute(['reference' => $reference]);
        } while ((int) $check->fetchColumn() > 0);

        return $reference;
    }

    public function settingValue(string $name, string $default = '0'): string
    {
        $statement = $this->db->prepare("SELECT value FROM settings WHERE name=:name");
        $statement->execute(['name' => $name]);
        $value = $statement->fetchColumn();

        return $value === false ? $default : (string) $value;
    }

    public function settingInteger(string $name, int $default, int $minimum, int $maximum): int
    {
        $value = filter_var($this->settingValue($name, (string) $default), FILTER_VALIDATE_INT);

        return $value !== false && $value >= $minimum && $value <= $maximum ? $value : $default;
    }

    private function lockBooking(int $bookingId): ?array
    {
        $statement = $this->db->prepare("
            SELECT id, room_id, start_at, end_at, status
            FROM bookings
            WHERE id = :booking_id
            FOR UPDATE
        ");
        $statement->execute(['booking_id' => $bookingId]);
        $booking = $statement->fetch();

        return $booking ?: null;
    }

    private function setBookingStatus(int $bookingId, string $status): void
    {
        $update = $this->db->prepare("
            UPDATE bookings SET status = :status WHERE id = :booking_id
        ");
        $update->execute(['status' => $status, 'booking_id' => $bookingId]);
    }

    private function recordStatus(int $bookingId, string $status, string $reason, int $staffId): void
    {
        $statement = $this->db->prepare("
            INSERT INTO booking_status_history (booking_id, status, reason, changed_by)
            VALUES (:booking_id, :status, :reason, :changed_by)
        ");
        $statement->execute([
            'booking_id' => $bookingId,
            'status' => $status,
            'reason' => substr($reason, 0, 255),
            'changed_by' => $staffId,
        ]);
    }

    private function recordAudit(int $userId, string $action, string $entity, int $entityId, string $details): void
    {
        $statement = $this->db->prepare("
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
}
