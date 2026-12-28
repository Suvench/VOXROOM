<?php

declare(strict_types=1);

final class StaffRoomSessionRepository
{
    public function __construct(private PDO $db)
    {
    }

    public function activeSessions(): array
    {
        return $this->db->query("
            SELECT rs.id, rs.booking_id, rs.room_id, rs.checked_in_at, rs.started_at,
                   rs.scheduled_end, b.reference, b.status AS booking_status,
                   c.full_name AS customer_name, r.name AS room_name, r.code AS room_code,
                   GREATEST(
                       0,
                       TIMESTAMPDIFF(SECOND, COALESCE(rs.started_at, rs.checked_in_at), CURRENT_TIMESTAMP)
                   ) AS elapsed_seconds,
                   CASE
                       WHEN rs.scheduled_end IS NULL THEN NULL
                       ELSE TIMESTAMPDIFF(SECOND, CURRENT_TIMESTAMP, rs.scheduled_end)
                   END AS remaining_seconds,
                   CASE
                       WHEN rs.scheduled_end IS NOT NULL AND rs.scheduled_end < CURRENT_TIMESTAMP THEN 1
                       ELSE 0
                   END AS is_overdue
            FROM room_sessions rs
            INNER JOIN bookings b ON b.id = rs.booking_id
            INNER JOIN customers c ON c.id = b.customer_id
            INNER JOIN rooms r ON r.id = rs.room_id
            WHERE rs.ended_at IS NULL
            ORDER BY rs.scheduled_end IS NULL, rs.scheduled_end, rs.checked_in_at
        ")->fetchAll();
    }

    public function endSession(int $sessionId, int $staffId): void
    {
        if ($sessionId < 1 || $staffId < 1) {
            throw new InvalidArgumentException('A valid room session and staff account are required.');
        }

        $this->db->beginTransaction();
        try {
            $sessionQuery = $this->db->prepare("
                SELECT id, booking_id, room_id, ended_at
                FROM room_sessions
                WHERE id = :session_id
                FOR UPDATE
            ");
            $sessionQuery->execute(['session_id' => $sessionId]);
            $session = $sessionQuery->fetch();
            if (!$session) {
                throw new DomainException('Room session not found.');
            }
            if ($session['ended_at'] !== null) {
                throw new DomainException('This room session has already ended.');
            }

            $bookingQuery = $this->db->prepare("
                SELECT id, reference, room_id, status
                FROM bookings
                WHERE id = :booking_id
                FOR UPDATE
            ");
            $bookingQuery->execute(['booking_id' => (int) $session['booking_id']]);
            $booking = $bookingQuery->fetch();
            if (!$booking || (int) $booking['room_id'] !== (int) $session['room_id']) {
                throw new DomainException('The room session is not associated with a valid booking assignment.');
            }
            if (!in_array($booking['status'], ['checked_in', 'completed'], true)) {
                throw new DomainException('Only a checked-in booking can have its room session ended.');
            }

            $roomQuery = $this->db->prepare("
                SELECT id, status
                FROM rooms
                WHERE id = :room_id
                FOR UPDATE
            ");
            $roomQuery->execute(['room_id' => (int) $session['room_id']]);
            $room = $roomQuery->fetch();
            if (!$room) {
                throw new DomainException('The assigned room no longer exists.');
            }

            $endSession = $this->db->prepare("
                UPDATE room_sessions
                SET ended_at = CURRENT_TIMESTAMP, ended_by = :staff_id
                WHERE id = :session_id AND ended_at IS NULL
            ");
            $endSession->execute([
                'staff_id' => $staffId,
                'session_id' => $sessionId,
            ]);
            if ($endSession->rowCount() !== 1) {
                throw new DomainException('This room session has already ended.');
            }

            $activeMaintenance = $this->db->prepare("
                SELECT COUNT(*)
                FROM maintenance
                WHERE room_id = :room_id
                  AND status IN ('scheduled', 'ongoing')
                  AND start_at <= CURRENT_TIMESTAMP
                  AND (end_at IS NULL OR end_at > CURRENT_TIMESTAMP)
            ");
            $activeMaintenance->execute(['room_id' => (int) $session['room_id']]);
            $nextRoomStatus = $room['status'] === 'maintenance'
                || (int) $activeMaintenance->fetchColumn() > 0
                ? 'maintenance'
                : 'cleaning';

            $roomUpdate = $this->db->prepare("
                UPDATE rooms
                SET status = :status
                WHERE id = :room_id
            ");
            $roomUpdate->execute([
                'status' => $nextRoomStatus,
                'room_id' => (int) $session['room_id'],
            ]);

            if ($booking['status'] === 'checked_in') {
                $bookingUpdate = $this->db->prepare("
                    UPDATE bookings
                    SET status = 'completed'
                    WHERE id = :booking_id AND status = 'checked_in'
                ");
                $bookingUpdate->execute(['booking_id' => (int) $booking['id']]);
                if ($bookingUpdate->rowCount() !== 1) {
                    throw new DomainException('The booking status changed before the session could be completed.');
                }

                $history = $this->db->prepare("
                    INSERT INTO booking_status_history (booking_id, status, reason, changed_by)
                    VALUES (:booking_id, 'completed', 'Room session ended by staff', :changed_by)
                ");
                $history->execute([
                    'booking_id' => (int) $booking['id'],
                    'changed_by' => $staffId,
                ]);
            }

            $audit = $this->db->prepare("
                INSERT INTO audit_logs (user_id, action, entity, entity_id, details)
                VALUES (:user_id, 'room_session_ended', 'room_session', :entity_id, :details)
            ");
            $audit->execute([
                'user_id' => $staffId,
                'entity_id' => $sessionId,
                'details' => 'Ended session for booking ' . $booking['reference']
                    . '; room released to ' . $nextRoomStatus,
            ]);

            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }
}
