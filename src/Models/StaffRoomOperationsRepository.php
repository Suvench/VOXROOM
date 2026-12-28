<?php

declare(strict_types=1);

final class StaffRoomOperationsRepository
{
    public function __construct(private PDO $db)
    {
    }

    public function rooms(): array
    {
        return $this->db->query("
            SELECT r.id, r.code, r.name, r.status, r.is_active, f.name AS floor_name,
                   (
                       SELECT cl.id
                       FROM cleaning_logs cl
                       WHERE cl.room_id = r.id AND cl.finished_at IS NULL
                       ORDER BY cl.started_at DESC, cl.id DESC
                       LIMIT 1
                   ) AS active_cleaning_id,
                   (
                       SELECT m.id
                       FROM maintenance m
                       WHERE m.room_id = r.id
                          AND m.status IN ('scheduled', 'ongoing')
                          AND (m.status = 'ongoing' OR m.start_at <= CURRENT_TIMESTAMP)
                       ORDER BY m.start_at DESC, m.id DESC
                       LIMIT 1
                   ) AS active_maintenance_id,
                   (
                       SELECT m.issue
                       FROM maintenance m
                       WHERE m.room_id = r.id
                          AND m.status IN ('scheduled', 'ongoing')
                       ORDER BY (m.status = 'ongoing') DESC, m.start_at, m.id
                       LIMIT 1
                   ) AS maintenance_issue
            FROM rooms r
            INNER JOIN floors f ON f.id = r.floor_id
            ORDER BY r.name
        ")->fetchAll();
    }

    public function maintenanceRecords(): array
    {
        return $this->db->query("
            SELECT m.id, m.room_id, m.issue, m.start_at, m.end_at, m.status,
                   r.name AS room_name, r.code AS room_code, u.full_name AS reported_name
            FROM maintenance m
            INNER JOIN rooms r ON r.id = m.room_id
            INNER JOIN users u ON u.id = m.reported_by
            ORDER BY FIELD(m.status, 'ongoing', 'scheduled', 'resolved') ,
                     m.start_at DESC, m.id DESC
            LIMIT 200
        ")->fetchAll();
    }

    public function turnoverMinutes(): int
    {
        $value = $this->db->query("
            SELECT value FROM settings WHERE name = 'turnover_minutes'
        ")->fetchColumn();

        return is_numeric($value) ? max(0, min((int) $value, 1440)) : 0;
    }

    public function markNeedsCleaning(int $roomId, int $staffId): void
    {
        $this->transaction(function () use ($roomId, $staffId): void {
            $room = $this->lockRoom($roomId);
            if ($room['status'] !== 'available') {
                throw new DomainException('Only an available room can be marked as needing cleaning.');
            }
            if ($this->hasCurrentMaintenance($roomId)) {
                throw new DomainException('A room under maintenance cannot be marked for cleaning.');
            }
            $this->assertNoCurrentWork($roomId);

            $update = $this->db->prepare("
                UPDATE rooms SET status = 'cleaning' WHERE id = :room_id
            ");
            $update->execute(['room_id' => $roomId]);
            $this->audit($staffId, 'room_marked_for_cleaning', 'room', $roomId, 'Room marked as needing cleaning');
        });
    }

    public function beginCleaning(int $roomId, int $staffId): void
    {
        $this->transaction(function () use ($roomId, $staffId): void {
            $room = $this->lockRoom($roomId);
            if ($room['status'] !== 'cleaning') {
                throw new DomainException('Mark the room as needing cleaning before starting a cleaning log.');
            }
            if ($this->hasCurrentMaintenance($roomId)) {
                throw new DomainException('A room under maintenance cannot begin cleaning.');
            }
            $this->assertNoCurrentWork($roomId);

            $openLog = $this->db->prepare("
                SELECT id FROM cleaning_logs
                WHERE room_id = :room_id AND finished_at IS NULL
                LIMIT 1
            ");
            $openLog->execute(['room_id' => $roomId]);
            if ($openLog->fetchColumn() !== false) {
                throw new DomainException('Cleaning has already begun for this room.');
            }

            $insert = $this->db->prepare("
                INSERT INTO cleaning_logs (room_id, started_at)
                VALUES (:room_id, CURRENT_TIMESTAMP)
            ");
            $insert->execute(['room_id' => $roomId]);
            $cleaningId = (int) $this->db->lastInsertId();
            $this->audit($staffId, 'room_cleaning_started', 'cleaning_log', $cleaningId, 'Cleaning started for room ' . $roomId);
        });
    }

    public function finishCleaning(int $roomId, int $staffId): void
    {
        $this->transaction(function () use ($roomId, $staffId): void {
            $room = $this->lockRoom($roomId);
            if ($room['status'] !== 'cleaning') {
                throw new DomainException('This room is not marked for cleaning.');
            }
            if ($this->hasCurrentMaintenance($roomId)) {
                throw new DomainException('Resolve the room maintenance before completing cleaning.');
            }
            if ($this->hasActiveSession($roomId)) {
                throw new DomainException('A room with an active session cannot finish cleaning.');
            }

            $logQuery = $this->db->prepare("
                SELECT id
                FROM cleaning_logs
                WHERE room_id = :room_id AND finished_at IS NULL
                ORDER BY started_at DESC, id DESC
                LIMIT 1
                FOR UPDATE
            ");
            $logQuery->execute(['room_id' => $roomId]);
            $cleaningId = $logQuery->fetchColumn();
            if ($cleaningId === false) {
                throw new DomainException('Start a cleaning log before marking the room clean.');
            }

            $finish = $this->db->prepare("
                UPDATE cleaning_logs
                SET finished_at = CURRENT_TIMESTAMP, finished_by = :staff_id
                WHERE id = :cleaning_id AND finished_at IS NULL
            ");
            $finish->execute([
                'staff_id' => $staffId,
                'cleaning_id' => (int) $cleaningId,
            ]);
            if ($finish->rowCount() !== 1) {
                throw new DomainException('This cleaning record has already been completed.');
            }

            $this->setAvailableUnlessMaintenance($roomId);
            $this->audit($staffId, 'room_cleaning_finished', 'cleaning_log', (int) $cleaningId, 'Cleaning finished for room ' . $roomId);
        });
    }

    public function createMaintenance(
        int $roomId,
        string $issue,
        string $status,
        ?DateTimeImmutable $scheduledStart,
        ?DateTimeImmutable $scheduledEnd,
        int $staffId
    ): void {
        $issue = trim($issue);
        if ($roomId < 1 || $staffId < 1 || $issue === '' || mb_strlen($issue) > 255) {
            throw new InvalidArgumentException('Enter a room and a maintenance description of up to 255 characters.');
        }
        if (!in_array($status, ['scheduled', 'ongoing'], true)) {
            throw new InvalidArgumentException('Select a supported maintenance status.');
        }
        if ($status === 'scheduled' && $scheduledStart === null) {
            throw new InvalidArgumentException('A scheduled maintenance start date is required.');
        }
        if ($scheduledEnd !== null && ($scheduledStart === null || $scheduledEnd <= $scheduledStart)) {
            throw new InvalidArgumentException('Maintenance must end after it starts.');
        }

        $this->transaction(function () use (
            $roomId,
            $issue,
            $status,
            $scheduledStart,
            $scheduledEnd,
            $staffId
        ): void {
            $room = $this->lockRoom($roomId);
            $now = new DateTimeImmutable('now');
            $start = $status === 'ongoing' ? $now : $scheduledStart;
            if ($status === 'scheduled' && $start <= $now) {
                throw new DomainException('Scheduled maintenance must start in the future. Use ongoing for work starting now.');
            }
            if ($status === 'ongoing' && !in_array($room['status'], ['available', 'maintenance'], true)) {
                throw new DomainException('Only an available room can be placed under maintenance.');
            }
            if ($status === 'ongoing' && $this->hasOpenCleaningLog($roomId)) {
                throw new DomainException('Finish or cancel the current cleaning before starting maintenance.');
            }

            $turnover = $this->turnoverMinutes();
            $windowStart = $start->modify("-{$turnover} minutes");
            $windowEnd = $scheduledEnd !== null
                ? $scheduledEnd->modify("+{$turnover} minutes")
                : new DateTimeImmutable('9999-12-31 23:59:59');
            $this->assertMaintenanceWindowAvailable($roomId, $windowStart, $windowEnd);
            $this->assertNoOverlappingMaintenance($roomId, $windowStart, $windowEnd);

            $insert = $this->db->prepare("
                INSERT INTO maintenance (room_id, issue, start_at, end_at, status, reported_by)
                VALUES (:room_id, :issue, :start_at, :end_at, :status, :reported_by)
            ");
            $insert->execute([
                'room_id' => $roomId,
                'issue' => $issue,
                'start_at' => $start->format('Y-m-d H:i:s'),
                'end_at' => $status === 'scheduled' && $scheduledEnd !== null
                    ? $scheduledEnd->format('Y-m-d H:i:s')
                    : null,
                'status' => $status,
                'reported_by' => $staffId,
            ]);
            $maintenanceId = (int) $this->db->lastInsertId();

            if ($status === 'ongoing') {
                $update = $this->db->prepare("
                    UPDATE rooms SET status = 'maintenance' WHERE id = :room_id
                ");
                $update->execute(['room_id' => $roomId]);
            }

            $this->audit(
                $staffId,
                'room_maintenance_created',
                'maintenance',
                $maintenanceId,
                'Created ' . $status . ' maintenance record for room ' . $roomId . '.'
            );
        });
    }

    public function resolveMaintenance(int $maintenanceId, int $staffId): void
    {
        if ($maintenanceId < 1 || $staffId < 1) {
            throw new InvalidArgumentException('A valid maintenance record and staff account are required.');
        }

        $this->transaction(function () use ($maintenanceId, $staffId): void {
            $roomLookup = $this->db->prepare("
                SELECT room_id FROM maintenance WHERE id = :maintenance_id
            ");
            $roomLookup->execute(['maintenance_id' => $maintenanceId]);
            $roomId = $roomLookup->fetchColumn();
            if ($roomId === false) {
                throw new DomainException('Maintenance record not found.');
            }

            $room = $this->lockRoom((int) $roomId);
            $maintenanceQuery = $this->db->prepare("
                SELECT id, room_id, status
                FROM maintenance
                WHERE id = :maintenance_id
                FOR UPDATE
            ");
            $maintenanceQuery->execute(['maintenance_id' => $maintenanceId]);
            $maintenance = $maintenanceQuery->fetch();
            if (!$maintenance || (int) $maintenance['room_id'] !== (int) $roomId) {
                throw new DomainException('Maintenance record not found.');
            }
            if ($maintenance['status'] !== 'ongoing') {
                throw new DomainException('Only ongoing maintenance can be marked resolved.');
            }
            if ($this->hasActiveSession((int) $roomId)) {
                throw new DomainException('A room with an active session cannot be released from maintenance.');
            }

            $resolve = $this->db->prepare("
                UPDATE maintenance
                SET status = 'resolved', end_at = CURRENT_TIMESTAMP
                WHERE id = :maintenance_id AND status = 'ongoing'
            ");
            $resolve->execute(['maintenance_id' => $maintenanceId]);
            if ($resolve->rowCount() !== 1) {
                throw new DomainException('This maintenance record was already updated.');
            }

            if ($room['status'] === 'maintenance' && !$this->hasCurrentMaintenance((int) $roomId)) {
                if ($this->hasOpenCleaningLog((int) $roomId)) {
                    $this->setRoomStatus((int) $roomId, 'cleaning');
                } else {
                    $this->setRoomStatus((int) $roomId, 'available');
                }
            }
            $this->audit(
                $staffId,
                'room_maintenance_resolved',
                'maintenance',
                $maintenanceId,
                'Resolved maintenance for room ' . $roomId
            );
        });
    }

    public function releaseRoomAfterMaintenance(int $roomId, int $staffId): void
    {
        $this->transaction(function () use ($roomId, $staffId): void {
            $room = $this->lockRoom($roomId);
            if ($room['status'] !== 'maintenance') {
                throw new DomainException('Only a room marked under maintenance can be released this way.');
            }
            if ($this->hasCurrentMaintenance($roomId)) {
                throw new DomainException('Resolve the active maintenance record before releasing this room.');
            }
            if ($this->hasOpenCleaningLog($roomId)) {
                throw new DomainException('Finish the open cleaning record before releasing this room.');
            }
            if ($this->hasActiveSession($roomId)) {
                throw new DomainException('A room with an active session cannot be released from maintenance.');
            }

            $this->assertNoCurrentWork($roomId);
            $this->setRoomStatus($roomId, 'available');
            $this->audit(
                $staffId,
                'room_released_after_maintenance',
                'room',
                $roomId,
                'Room marked available after maintenance'
            );
        });
    }

    private function lockRoom(int $roomId): array
    {
        if ($roomId < 1) {
            throw new InvalidArgumentException('Select a valid room.');
        }

        $query = $this->db->prepare("
            SELECT id, status, is_active FROM rooms WHERE id = :room_id FOR UPDATE
        ");
        $query->execute(['room_id' => $roomId]);
        $room = $query->fetch();
        if (!$room) {
            throw new DomainException('Room not found.');
        }

        return $room;
    }

    private function assertNoCurrentWork(int $roomId): void
    {
        if ($this->hasActiveSession($roomId)) {
            throw new DomainException('A room with an active session cannot be cleaned.');
        }

        $turnover = $this->turnoverMinutes();
        $bookingCheck = $this->db->prepare("
            SELECT reference
            FROM bookings
            WHERE room_id = :room_id
              AND status IN ('pending', 'confirmed', 'checked_in')
              AND start_at < :check_end
              AND end_at > :check_start
            LIMIT 1
        ");
        $now = new DateTimeImmutable('now');
        $bookingCheck->execute([
            'room_id' => $roomId,
            'check_start' => $now->modify("-{$turnover} minutes")->format('Y-m-d H:i:s'),
            'check_end' => $now->modify("+{$turnover} minutes")->format('Y-m-d H:i:s'),
        ]);
        if ($bookingCheck->fetchColumn() !== false) {
            throw new DomainException('A booking is within the room turnover window.');
        }
    }

    private function assertMaintenanceWindowAvailable(
        int $roomId,
        DateTimeImmutable $windowStart,
        DateTimeImmutable $windowEnd
    ): void {
        $bookingCheck = $this->db->prepare("
            SELECT reference
            FROM bookings
            WHERE room_id = :room_id
              AND status IN ('pending', 'confirmed', 'checked_in')
              AND start_at < :window_end
              AND end_at > :window_start
            LIMIT 1
        ");
        $bookingCheck->execute([
            'room_id' => $roomId,
            'window_start' => $windowStart->format('Y-m-d H:i:s'),
            'window_end' => $windowEnd->format('Y-m-d H:i:s'),
        ]);
        if ($bookingCheck->fetchColumn() !== false) {
            throw new DomainException('Maintenance cannot overlap an active or upcoming booking, including turnover time.');
        }

        $sessionCheck = $this->db->prepare("
            SELECT id
            FROM room_sessions
            WHERE room_id = :room_id
              AND ended_at IS NULL
              AND checked_in_at < :window_end
              AND (scheduled_end IS NULL OR scheduled_end > :window_start)
            LIMIT 1
        ");
        $sessionCheck->execute([
            'room_id' => $roomId,
            'window_start' => $windowStart->format('Y-m-d H:i:s'),
            'window_end' => $windowEnd->format('Y-m-d H:i:s'),
        ]);
        if ($sessionCheck->fetchColumn() !== false) {
            throw new DomainException('Maintenance cannot overlap an active room session.');
        }
    }

    private function assertNoOverlappingMaintenance(
        int $roomId,
        DateTimeImmutable $windowStart,
        DateTimeImmutable $windowEnd
    ): void {
        $query = $this->db->prepare("
            SELECT id
            FROM maintenance
            WHERE room_id = :room_id
              AND status IN ('scheduled', 'ongoing')
              AND start_at < :window_end
              AND (end_at IS NULL OR end_at > :window_start)
            LIMIT 1
        ");
        $query->execute([
            'room_id' => $roomId,
            'window_start' => $windowStart->format('Y-m-d H:i:s'),
            'window_end' => $windowEnd->format('Y-m-d H:i:s'),
        ]);
        if ($query->fetchColumn() !== false) {
            throw new DomainException('This room already has overlapping scheduled or ongoing maintenance.');
        }
    }

    private function hasCurrentMaintenance(int $roomId): bool
    {
        $query = $this->db->prepare("
            SELECT COUNT(*)
            FROM maintenance
            WHERE room_id = :room_id
              AND status IN ('scheduled', 'ongoing')
              AND start_at <= CURRENT_TIMESTAMP
              AND (end_at IS NULL OR end_at > CURRENT_TIMESTAMP)
        ");
        $query->execute(['room_id' => $roomId]);

        return (int) $query->fetchColumn() > 0;
    }

    private function hasActiveSession(int $roomId): bool
    {
        $query = $this->db->prepare("
            SELECT COUNT(*) FROM room_sessions
            WHERE room_id = :room_id AND ended_at IS NULL
        ");
        $query->execute(['room_id' => $roomId]);

        return (int) $query->fetchColumn() > 0;
    }

    private function hasOpenCleaningLog(int $roomId): bool
    {
        $query = $this->db->prepare("
            SELECT COUNT(*) FROM cleaning_logs
            WHERE room_id = :room_id AND finished_at IS NULL
        ");
        $query->execute(['room_id' => $roomId]);

        return (int) $query->fetchColumn() > 0;
    }

    private function setAvailableUnlessMaintenance(int $roomId): void
    {
        $status = $this->hasCurrentMaintenance($roomId) ? 'maintenance' : 'available';
        $this->setRoomStatus($roomId, $status);
    }

    private function setRoomStatus(int $roomId, string $status): void
    {
        $update = $this->db->prepare("
            UPDATE rooms SET status = :status WHERE id = :room_id
        ");
        $update->execute([
            'status' => $status,
            'room_id' => $roomId,
        ]);
    }

    private function audit(int $staffId, string $action, string $entity, int $entityId, string $details): void
    {
        $query = $this->db->prepare("
            INSERT INTO audit_logs (user_id, action, entity, entity_id, details)
            VALUES (:user_id, :action, :entity, :entity_id, :details)
        ");
        $query->execute([
            'user_id' => $staffId,
            'action' => $action,
            'entity' => $entity,
            'entity_id' => $entityId,
            'details' => $details,
        ]);
    }

    private function transaction(callable $operation): void
    {
        $this->db->beginTransaction();
        try {
            $operation();
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }
}
