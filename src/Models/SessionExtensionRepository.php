<?php

declare(strict_types=1);

final class SessionExtensionRepository
{
    private const REQUEST_PREFIX = 'Extension request:';

    public function __construct(
        private PDO $db,
        private BookingRepository $bookingRepository
    ) {
    }

    public function activeSessionForOwnedBooking(int $bookingId, int $customerId): ?array
    {
        $statement = $this->db->prepare("
            SELECT rs.id AS session_id, rs.scheduled_end, r.extension_rate,
                   r.name AS room_name, r.code AS room_code
            FROM room_sessions rs
            INNER JOIN bookings b ON b.id = rs.booking_id
            INNER JOIN rooms r ON r.id = rs.room_id
            WHERE b.id = :booking_id
              AND b.customer_id = :customer_id
              AND b.status = 'checked_in'
              AND rs.ended_at IS NULL
        ");
        $statement->execute([
            'booking_id' => $bookingId,
            'customer_id' => $customerId,
        ]);
        $session = $statement->fetch();

        return $session ?: null;
    }

    public function hasPendingRequestForOwnedBooking(int $bookingId, int $customerId): bool
    {
        $statement = $this->db->prepare("
            SELECT COUNT(*)
            FROM booking_change_requests cr
            INNER JOIN bookings b ON b.id = cr.booking_id
            WHERE cr.booking_id = :booking_id
              AND b.customer_id = :customer_id
              AND cr.status = 'pending'
              AND cr.details LIKE :prefix
        ");
        $statement->execute([
            'booking_id' => $bookingId,
            'customer_id' => $customerId,
            'prefix' => self::REQUEST_PREFIX . '%',
        ]);

        return (int) $statement->fetchColumn() > 0;
    }

    public function historyForOwnedBooking(int $bookingId, int $customerId): array
    {
        $statement = $this->db->prepare("
            SELECT se.id, se.minutes, se.fee, se.created_at,
                   u.full_name AS approved_by_name
            FROM session_extensions se
            INNER JOIN room_sessions rs ON rs.id = se.session_id
            INNER JOIN bookings b ON b.id = rs.booking_id
            LEFT JOIN users u ON u.id = se.approved_by
            WHERE b.id = :booking_id AND b.customer_id = :customer_id
            ORDER BY se.created_at DESC, se.id DESC
        ");
        $statement->execute([
            'booking_id' => $bookingId,
            'customer_id' => $customerId,
        ]);

        return $statement->fetchAll();
    }

    public function requestExtension(int $bookingId, int $customerId, int $minutes): void
    {
        if ($bookingId < 1 || $customerId < 1 || $minutes < 1) {
            throw new InvalidArgumentException('Choose a valid extension duration.');
        }

        $this->db->beginTransaction();
        try {
            $sessionIdQuery = $this->db->prepare("
                SELECT rs.id
                FROM room_sessions rs
                INNER JOIN bookings b ON b.id = rs.booking_id
                WHERE b.id = :booking_id
                  AND b.customer_id = :customer_id
                  AND rs.ended_at IS NULL
            ");
            $sessionIdQuery->execute([
                'booking_id' => $bookingId,
                'customer_id' => $customerId,
            ]);
            $sessionId = $sessionIdQuery->fetchColumn();
            if ($sessionId === false) {
                throw new DomainException('An active room session is required to request an extension.');
            }

            $sessionQuery = $this->db->prepare("
                SELECT id, booking_id, room_id, scheduled_end, ended_at
                FROM room_sessions
                WHERE id = :session_id
                FOR UPDATE
            ");
            $sessionQuery->execute(['session_id' => (int) $sessionId]);
            $session = $sessionQuery->fetch();
            if (!$session || $session['ended_at'] !== null) {
                throw new DomainException('This room session is no longer active.');
            }

            $booking = $this->lockOwnedBooking($bookingId, $customerId);
            if (!$booking || $booking['status'] !== 'checked_in') {
                throw new DomainException('Only a customer with an active checked-in booking can request an extension.');
            }

            $room = $this->lockRoom((int) $session['room_id']);
            if (!$room) {
                throw new DomainException('The assigned room is unavailable.');
            }
            $this->validateExtension($booking, $session, $room, $minutes);

            $pendingQuery = $this->db->prepare("
                SELECT COUNT(*)
                FROM booking_change_requests
                WHERE booking_id = :booking_id
                  AND status = 'pending'
                  AND details LIKE :prefix
            ");
            $pendingQuery->execute([
                'booking_id' => $bookingId,
                'prefix' => self::REQUEST_PREFIX . '%',
            ]);
            if ((int) $pendingQuery->fetchColumn() > 0) {
                throw new DomainException('An extension request is already pending for this session.');
            }

            $request = $this->db->prepare("
                INSERT INTO booking_change_requests (booking_id, details, status)
                VALUES (:booking_id, :details, 'pending')
            ");
            $request->execute([
                'booking_id' => $bookingId,
                'details' => self::REQUEST_PREFIX . ' ' . $minutes . ' minutes',
            ]);

            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    public function pendingRequests(): array
    {
        $requests = $this->db->query("
            SELECT cr.id AS request_id, cr.booking_id, cr.details, cr.created_at,
                   b.reference, b.status AS booking_status, b.start_at, b.end_at,
                   c.full_name AS customer_name, c.email AS customer_email,
                   r.name AS room_name, r.code AS room_code, r.extension_rate,
                   rs.id AS session_id, rs.scheduled_end
            FROM booking_change_requests cr
            INNER JOIN bookings b ON b.id = cr.booking_id
            INNER JOIN customers c ON c.id = b.customer_id
            INNER JOIN rooms r ON r.id = b.room_id
            LEFT JOIN room_sessions rs
                ON rs.booking_id = b.id AND rs.ended_at IS NULL
            WHERE cr.status = 'pending'
              AND cr.details LIKE 'Extension request:%'
            ORDER BY cr.created_at, cr.id
        ")->fetchAll();

        foreach ($requests as &$request) {
            if (preg_match('/^Extension request: ([1-9][0-9]{0,4}) minutes$/', $request['details'], $matches)) {
                $request['requested_minutes'] = (int) $matches[1];
                $request['estimated_fee'] = $this->calculateFee(
                    (string) $request['extension_rate'],
                    $request['requested_minutes']
                );
            } else {
                $request['requested_minutes'] = null;
                $request['estimated_fee'] = null;
            }
        }
        unset($request);

        return $requests;
    }

    public function approvedHistory(): array
    {
        return $this->db->query("
            SELECT se.id, se.minutes, se.fee, se.created_at,
                   b.reference, c.full_name AS customer_name,
                   r.name AS room_name, r.code AS room_code,
                   u.full_name AS approved_by_name
            FROM session_extensions se
            INNER JOIN room_sessions rs ON rs.id = se.session_id
            INNER JOIN bookings b ON b.id = rs.booking_id
            INNER JOIN customers c ON c.id = b.customer_id
            INNER JOIN rooms r ON r.id = rs.room_id
            INNER JOIN users u ON u.id = se.approved_by
            ORDER BY se.created_at DESC, se.id DESC
            LIMIT 200
        ")->fetchAll();
    }

    public function resolveRequest(int $requestId, string $decision, int $staffId): void
    {
        if ($requestId < 1 || $staffId < 1 || !in_array($decision, ['approved', 'rejected'], true)) {
            throw new InvalidArgumentException('Choose a valid extension request action.');
        }

        $this->db->beginTransaction();
        try {
            $requestQuery = $this->db->prepare("
                SELECT id, booking_id, details, status
                FROM booking_change_requests
                WHERE id = :request_id AND details LIKE :prefix
                FOR UPDATE
            ");
            $requestQuery->execute([
                'request_id' => $requestId,
                'prefix' => self::REQUEST_PREFIX . '%',
            ]);
            $request = $requestQuery->fetch();
            if (!$request || $request['status'] !== 'pending') {
                throw new DomainException('This extension request is no longer pending.');
            }

            $requestedMinutes = null;
            if (preg_match('/^Extension request: ([1-9][0-9]{0,4}) minutes$/', $request['details'], $matches)) {
                $requestedMinutes = (int) $matches[1];
            }

            $newEnd = null;
            $fee = null;
            $booking = null;
            if ($decision === 'approved') {
                if ($requestedMinutes === null) {
                    throw new DomainException('The extension request has an invalid duration.');
                }

                $sessionQuery = $this->db->prepare("
                    SELECT id, booking_id, room_id, scheduled_end, ended_at
                    FROM room_sessions
                    WHERE booking_id = :booking_id AND ended_at IS NULL
                    FOR UPDATE
                ");
                $sessionQuery->execute(['booking_id' => (int) $request['booking_id']]);
                $session = $sessionQuery->fetch();
                if (!$session) {
                    throw new DomainException('The room session has ended; this extension cannot be approved.');
                }

                $booking = $this->lockBooking((int) $request['booking_id']);
                if (!$booking || $booking['status'] !== 'checked_in') {
                    throw new DomainException('Only an active checked-in booking can be extended.');
                }

                $room = $this->lockRoom((int) $session['room_id']);
                if (!$room) {
                    throw new DomainException('The assigned room is unavailable.');
                }
                $extension = $this->validateExtension($booking, $session, $room, $requestedMinutes);
                $newEnd = $extension['new_end'];
                $fee = $extension['fee'];

                $sessionUpdate = $this->db->prepare("
                    UPDATE room_sessions
                    SET scheduled_end = :scheduled_end
                    WHERE id = :session_id AND ended_at IS NULL
                ");
                $sessionUpdate->execute([
                    'scheduled_end' => $newEnd->format('Y-m-d H:i:s'),
                    'session_id' => (int) $session['id'],
                ]);
                if ($sessionUpdate->rowCount() !== 1) {
                    throw new DomainException('The room session ended before the extension could be applied.');
                }

                $bookingUpdate = $this->db->prepare("
                    UPDATE bookings
                    SET end_at = :end_at
                    WHERE id = :booking_id AND status = 'checked_in'
                ");
                $bookingUpdate->execute([
                    'end_at' => $newEnd->format('Y-m-d H:i:s'),
                    'booking_id' => (int) $booking['id'],
                ]);
                if ($bookingUpdate->rowCount() !== 1) {
                    throw new DomainException('The booking changed before the extension could be applied.');
                }

                $extensionInsert = $this->db->prepare("
                    INSERT INTO session_extensions (session_id, minutes, fee, approved_by)
                    VALUES (:session_id, :minutes, :fee, :approved_by)
                ");
                $extensionInsert->execute([
                    'session_id' => (int) $session['id'],
                    'minutes' => $requestedMinutes,
                    'fee' => $fee,
                    'approved_by' => $staffId,
                ]);
            }

            $requestUpdate = $this->db->prepare("
                UPDATE booking_change_requests
                SET status = :status, handled_by = :handled_by
                WHERE id = :request_id AND status = 'pending'
            ");
            $requestUpdate->execute([
                'status' => $decision,
                'handled_by' => $staffId,
                'request_id' => $requestId,
            ]);
            if ($requestUpdate->rowCount() !== 1) {
                throw new DomainException('Extension request has already been processed.');
            }

            $audit = $this->db->prepare("
                INSERT INTO audit_logs (user_id, action, entity, entity_id, details)
                VALUES (:user_id, :action, 'booking_change_request', :entity_id, :details)
            ");
            $auditDetails = 'Extension request #' . $requestId . ' ' . $decision;
            if ($booking) {
                $auditDetails .= ' for booking ' . $booking['reference']
                    . ' (' . $requestedMinutes . ' minutes';
                if ($fee !== null) {
                    $auditDetails .= ', fee ' . $fee;
                }
                $auditDetails .= ')';
            }
            $audit->execute([
                'user_id' => $staffId,
                'action' => 'session_extension_request_' . $decision,
                'entity_id' => $requestId,
                'details' => $auditDetails,
            ]);

            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    private function lockOwnedBooking(int $bookingId, int $customerId): ?array
    {
        $statement = $this->db->prepare("
            SELECT id, customer_id, room_id, reference, start_at, end_at, status
            FROM bookings
            WHERE id = :booking_id AND customer_id = :customer_id
            FOR UPDATE
        ");
        $statement->execute([
            'booking_id' => $bookingId,
            'customer_id' => $customerId,
        ]);
        $booking = $statement->fetch();

        return $booking ?: null;
    }

    private function lockBooking(int $bookingId): ?array
    {
        $statement = $this->db->prepare("
            SELECT id, room_id, reference, start_at, end_at, status
            FROM bookings
            WHERE id = :booking_id
            FOR UPDATE
        ");
        $statement->execute(['booking_id' => $bookingId]);
        $booking = $statement->fetch();

        return $booking ?: null;
    }

    private function lockRoom(int $roomId): ?array
    {
        $statement = $this->db->prepare("
            SELECT id, status, is_active, extension_rate
            FROM rooms
            WHERE id = :room_id
            FOR UPDATE
        ");
        $statement->execute(['room_id' => $roomId]);
        $room = $statement->fetch();

        return $room ?: null;
    }

    private function validateExtension(array $booking, array $session, array $room, int $minutes): array
    {
        if ($minutes < 1 || $minutes > 65535) {
            throw new DomainException('Extension duration must be a positive number of minutes.');
        }
        if ($booking['status'] !== 'checked_in' || $session['ended_at'] !== null) {
            throw new DomainException('An active checked-in session is required.');
        }
        if (!(int) $room['is_active'] || $room['status'] !== 'occupied') {
            throw new DomainException('The room is not available for an extension.');
        }
        if ($session['scheduled_end'] === null || $session['scheduled_end'] !== $booking['end_at']) {
            throw new DomainException('The current session schedule is unavailable or out of date.');
        }

        $start = new DateTimeImmutable($booking['start_at']);
        $currentEnd = new DateTimeImmutable($session['scheduled_end']);
        $databaseNow = new DateTimeImmutable((string) $this->db->query('SELECT CURRENT_TIMESTAMP')->fetchColumn());
        if ($currentEnd <= $databaseNow) {
            throw new DomainException('An extension must be requested before the scheduled end time.');
        }

        $newEnd = $currentEnd->modify('+' . $minutes . ' minutes');
        $maximumDuration = $this->bookingRepository->maximumBookingDurationMinutes();
        $totalMinutes = ($newEnd->getTimestamp() - $start->getTimestamp()) / 60;
        if ($totalMinutes > $maximumDuration) {
            throw new DomainException(
                'The extension would exceed the maximum booking duration of '
                . $maximumDuration . ' minutes.'
            );
        }
        if (!$this->bookingRepository->isWithinOperatingHours($start, $newEnd)) {
            throw new DomainException('The extension would exceed operating hours.');
        }

        $turnover = max(0, $this->bookingRepository->turnoverMinutes());
        $checkStart = $currentEnd->modify("-{$turnover} minutes")->format('Y-m-d H:i:s');
        $checkEnd = $newEnd->modify("+{$turnover} minutes")->format('Y-m-d H:i:s');
        $bookingConflict = $this->db->prepare("
            SELECT reference
            FROM bookings
            WHERE room_id = :room_id
              AND id <> :booking_id
              AND status IN ('pending', 'confirmed', 'checked_in')
              AND start_at < :check_end
              AND end_at > :check_start
            ORDER BY start_at
            LIMIT 1
        ");
        $bookingConflict->execute([
            'room_id' => (int) $booking['room_id'],
            'booking_id' => (int) $booking['id'],
            'check_start' => $checkStart,
            'check_end' => $checkEnd,
        ]);
        $conflictingReference = $bookingConflict->fetchColumn();
        if ($conflictingReference !== false) {
            throw new DomainException(
                'The room cannot be extended because booking ' . $conflictingReference . ' conflicts with the extension.'
            );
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
            'room_id' => (int) $booking['room_id'],
            'check_start' => $checkStart,
            'check_end' => $checkEnd,
        ]);
        if ((int) $maintenanceConflict->fetchColumn() > 0) {
            throw new DomainException('The room cannot be extended because maintenance is scheduled during the extension.');
        }

        return [
            'new_end' => $newEnd,
            'fee' => $this->calculateFee((string) $room['extension_rate'], $minutes),
        ];
    }

    private function calculateFee(string $hourlyRate, int $minutes): string
    {
        return number_format(
            round(((float) $hourlyRate * $minutes) / 60, 2, PHP_ROUND_HALF_UP),
            2,
            '.',
            ''
        );
    }
}
