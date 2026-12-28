<?php

declare(strict_types=1);

final class ReportRepository
{
    public function __construct(private PDO $db)
    {
    }

    public function report(
        string $type,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        string $search,
        string $sort,
        string $direction,
        bool $includeExtensionFees
    ): array {
        return match ($type) {
            'booking-summary' => $this->bookingSummary($from, $to, $search, $sort, $direction),
            'daily-bookings' => $this->bookingPeriods('daily', $from, $to, $search, $sort, $direction),
            'weekly-bookings' => $this->bookingPeriods('weekly', $from, $to, $search, $sort, $direction),
            'monthly-bookings' => $this->bookingPeriods('monthly', $from, $to, $search, $sort, $direction),
            'daily-revenue' => $this->revenuePeriods('daily', $from, $to, $search, $sort, $direction),
            'weekly-revenue' => $this->revenuePeriods('weekly', $from, $to, $search, $sort, $direction),
            'monthly-revenue' => $this->revenuePeriods('monthly', $from, $to, $search, $sort, $direction),
            'payment-methods' => $this->paymentMethods($from, $to, $search, $sort, $direction),
            'room-utilization' => $this->roomUtilization($from, $to, $search, $sort, $direction),
            'category-performance' => $this->categoryPerformance($from, $to, $search, $sort, $direction),
            'cancellations' => $this->bookingStatusEvents('cancelled', $from, $to, $search, $sort, $direction),
            'rejections' => $this->bookingStatusEvents('rejected', $from, $to, $search, $sort, $direction),
            'customer-history' => $this->customerHistory($from, $to, $search, $sort, $direction),
            'extensions' => $this->extensions($from, $to, $search, $sort, $direction, $includeExtensionFees),
            'cleaning' => $this->cleaning($from, $to, $search, $sort, $direction),
            'maintenance' => $this->maintenance($from, $to, $search, $sort, $direction),
            default => throw new InvalidArgumentException('Select a supported report.'),
        };
    }

    private function bookingSummary(
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        string $search,
        string $sort,
        string $direction
    ): array {
        $sql = "
            SELECT b.status, COUNT(*) AS booking_count
            FROM bookings b
            INNER JOIN customers c ON c.id = b.customer_id
            WHERE b.start_at >= :date_from AND b.start_at < :date_until
        ";
        $params = $this->dateParams($from, $to);
        $sql .= $this->bookingSearch($search, $params);
        $sorts = ['booking_count' => 'Booking count', 'status' => 'Status'];
        $sql .= ' GROUP BY b.status ORDER BY ' . $this->orderBy($sort, $sorts, 'booking_count', $direction);

        $query = $this->db->prepare($sql);
        $query->execute($params);

        return $this->result('Booking summary by status', [
            ['key' => 'status', 'label' => 'Status', 'type' => 'status'],
            ['key' => 'booking_count', 'label' => 'Bookings', 'type' => 'number'],
        ], $query->fetchAll(), $sorts, $sort, $direction);
    }

    private function bookingPeriods(
        string $grain,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        string $search,
        string $sort,
        string $direction
    ): array {
        [$period, $groupBy] = match ($grain) {
            'daily' => ["DATE(b.start_at)", "DATE(b.start_at)"],
            'weekly' => [
                "DATE_SUB(DATE(b.start_at), INTERVAL WEEKDAY(b.start_at) DAY)",
                "DATE_SUB(DATE(b.start_at), INTERVAL WEEKDAY(b.start_at) DAY)",
            ],
            default => ["DATE_FORMAT(b.start_at, '%Y-%m')", "DATE_FORMAT(b.start_at, '%Y-%m')"],
        };
        $sql = "
            SELECT {$period} AS period,
                   COUNT(*) AS booking_count,
                   SUM(b.status = 'pending') AS pending,
                   SUM(b.status = 'confirmed') AS confirmed,
                   SUM(b.status = 'checked_in') AS checked_in,
                   SUM(b.status = 'completed') AS completed,
                   SUM(b.status = 'cancelled') AS cancelled,
                   SUM(b.status = 'rejected') AS rejected,
                   SUM(b.status = 'no_show') AS no_show
            FROM bookings b
            INNER JOIN customers c ON c.id = b.customer_id
            WHERE b.start_at >= :date_from AND b.start_at < :date_until
        ";
        $params = $this->dateParams($from, $to);
        $sql .= $this->bookingSearch($search, $params);
        $sorts = ['period' => 'Period', 'booking_count' => 'Booking count'];
        $sql .= ' GROUP BY ' . $groupBy . ' ORDER BY ' . $this->orderBy($sort, $sorts, 'period', $direction);

        $query = $this->db->prepare($sql);
        $query->execute($params);

        return $this->result(ucfirst($grain) . ' booking report', [
            ['key' => 'period', 'label' => $grain === 'weekly' ? 'Week starting' : ucfirst($grain), 'type' => $grain === 'monthly' ? 'text' : 'date'],
            ['key' => 'booking_count', 'label' => 'Bookings', 'type' => 'number'],
            ['key' => 'pending', 'label' => 'Pending', 'type' => 'number'],
            ['key' => 'confirmed', 'label' => 'Confirmed', 'type' => 'number'],
            ['key' => 'checked_in', 'label' => 'Checked in', 'type' => 'number'],
            ['key' => 'completed', 'label' => 'Completed', 'type' => 'number'],
            ['key' => 'cancelled', 'label' => 'Cancelled', 'type' => 'number'],
            ['key' => 'rejected', 'label' => 'Rejected', 'type' => 'number'],
            ['key' => 'no_show', 'label' => 'No-show', 'type' => 'number'],
        ], $query->fetchAll(), $sorts, $sort, $direction);
    }

    private function revenuePeriods(
        string $grain,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        string $search,
        string $sort,
        string $direction
    ): array {
        [$period, $groupBy] = match ($grain) {
            'daily' => ['DATE(p.created_at)', 'DATE(p.created_at)'],
            'weekly' => [
                'DATE_SUB(DATE(p.created_at), INTERVAL WEEKDAY(p.created_at) DAY)',
                'DATE_SUB(DATE(p.created_at), INTERVAL WEEKDAY(p.created_at) DAY)',
            ],
            default => ["DATE_FORMAT(p.created_at, '%Y-%m')", "DATE_FORMAT(p.created_at, '%Y-%m')"],
        };
        $sql = "
            SELECT {$period} AS period,
                   COUNT(*) AS payment_count,
                   SUM(CASE WHEN p.type = 'refund' THEN 0.00 ELSE p.amount END) AS collected,
                   SUM(CASE WHEN p.type = 'refund' THEN p.amount ELSE 0.00 END) AS refunds,
                   SUM(CASE WHEN p.type = 'refund' THEN -p.amount ELSE p.amount END) AS net_revenue
            FROM payments p
            INNER JOIN bookings b ON b.id = p.booking_id
            INNER JOIN customers c ON c.id = b.customer_id
            WHERE p.created_at >= :date_from AND p.created_at < :date_until
        ";
        $params = $this->dateParams($from, $to, 'date_from', 'date_until', '00:00:00');
        $params['date_until'] = $to->modify('+1 day')->format('Y-m-d 00:00:00');
        $sql .= $this->paymentSearch($search, $params);
        $sorts = ['period' => 'Period', 'net_revenue' => 'Net revenue', 'payment_count' => 'Payment count'];
        $sql .= ' GROUP BY ' . $groupBy . ' ORDER BY ' . $this->orderBy($sort, $sorts, 'period', $direction);

        $query = $this->db->prepare($sql);
        $query->execute($params);

        return $this->result(ucfirst($grain) . ' recorded revenue report', [
            ['key' => 'period', 'label' => $grain === 'weekly' ? 'Week starting' : ucfirst($grain), 'type' => $grain === 'monthly' ? 'text' : 'date'],
            ['key' => 'payment_count', 'label' => 'Payment records', 'type' => 'number'],
            ['key' => 'collected', 'label' => 'Collected', 'type' => 'currency'],
            ['key' => 'refunds', 'label' => 'Refunds', 'type' => 'currency'],
            ['key' => 'net_revenue', 'label' => 'Net revenue', 'type' => 'currency'],
        ], $query->fetchAll(), $sorts, $sort, $direction);
    }

    private function paymentMethods(
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        string $search,
        string $sort,
        string $direction
    ): array {
        $sql = "
            SELECT p.method,
                   COUNT(*) AS payment_count,
                   SUM(CASE WHEN p.type = 'refund' THEN 0.00 ELSE p.amount END) AS collected,
                   SUM(CASE WHEN p.type = 'refund' THEN p.amount ELSE 0.00 END) AS refunds,
                   SUM(CASE WHEN p.type = 'refund' THEN -p.amount ELSE p.amount END) AS net_revenue
            FROM payments p
            INNER JOIN bookings b ON b.id = p.booking_id
            INNER JOIN customers c ON c.id = b.customer_id
            WHERE p.created_at >= :date_from AND p.created_at < :date_until
        ";
        $params = $this->dateParams($from, $to, 'date_from', 'date_until', '00:00:00');
        $params['date_until'] = $to->modify('+1 day')->format('Y-m-d 00:00:00');
        $sql .= $this->paymentSearch($search, $params);
        $sorts = ['net_revenue' => 'Net revenue', 'method' => 'Payment method', 'payment_count' => 'Payment count'];
        $sql .= ' GROUP BY p.method ORDER BY ' . $this->orderBy($sort, $sorts, 'net_revenue', $direction);

        $query = $this->db->prepare($sql);
        $query->execute($params);

        return $this->result('Payment method summary', [
            ['key' => 'method', 'label' => 'Method', 'type' => 'text'],
            ['key' => 'payment_count', 'label' => 'Payment records', 'type' => 'number'],
            ['key' => 'collected', 'label' => 'Collected', 'type' => 'currency'],
            ['key' => 'refunds', 'label' => 'Refunds', 'type' => 'currency'],
            ['key' => 'net_revenue', 'label' => 'Net revenue', 'type' => 'currency'],
        ], $query->fetchAll(), $sorts, $sort, $direction);
    }

    private function roomUtilization(
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        string $search,
        string $sort,
        string $direction
    ): array {
        $sql = "
            SELECT r.name AS room_name, r.code AS room_code, c.name AS category_name,
                   COALESCE(session_totals.session_count, 0) AS session_count,
                   ROUND(COALESCE(session_totals.session_seconds, 0) / 3600, 2) AS session_hours
            FROM rooms r
            INNER JOIN room_categories c ON c.id = r.category_id
            LEFT JOIN (
                SELECT rs.room_id,
                       COUNT(*) AS session_count,
                       SUM(GREATEST(
                           0,
                           TIMESTAMPDIFF(
                               SECOND,
                               GREATEST(rs.checked_in_at, :clip_start),
                               LEAST(COALESCE(rs.ended_at, CURRENT_TIMESTAMP), :clip_end)
                           )
                       )) AS session_seconds
                FROM room_sessions rs
                WHERE rs.checked_in_at < :filter_end
                  AND COALESCE(rs.ended_at, CURRENT_TIMESTAMP) > :filter_start
                GROUP BY rs.room_id
            ) session_totals ON session_totals.room_id = r.id
            WHERE r.is_active = 1
        ";
        $params = [
            'clip_start' => $from->format('Y-m-d 00:00:00'),
            'clip_end' => $to->modify('+1 day')->format('Y-m-d 00:00:00'),
            'filter_end' => $to->modify('+1 day')->format('Y-m-d 00:00:00'),
            'filter_start' => $from->format('Y-m-d 00:00:00'),
        ];
        if ($search !== '') {
            $sql .= ' AND (r.name LIKE :room_search OR r.code LIKE :code_search OR c.name LIKE :category_search)';
            $term = '%' . $search . '%';
            $params['room_search'] = $term;
            $params['code_search'] = $term;
            $params['category_search'] = $term;
        }
        $sorts = [
            'session_hours' => 'Session hours',
            'session_count' => 'Sessions',
            'room_name' => 'Room',
            'category_name' => 'Category',
        ];
        $sql .= ' ORDER BY ' . $this->orderBy($sort, $sorts, 'session_hours', $direction);
        $query = $this->db->prepare($sql);
        $query->execute($params);

        return $this->result('Room utilization by actual session time', [
            ['key' => 'room_name', 'label' => 'Room', 'type' => 'text'],
            ['key' => 'room_code', 'label' => 'Room code', 'type' => 'text'],
            ['key' => 'category_name', 'label' => 'Category', 'type' => 'text'],
            ['key' => 'session_count', 'label' => 'Sessions', 'type' => 'number'],
            ['key' => 'session_hours', 'label' => 'Recorded session hours', 'type' => 'decimal'],
        ], $query->fetchAll(), $sorts, $sort, $direction);
    }

    private function categoryPerformance(
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        string $search,
        string $sort,
        string $direction
    ): array {
        $sql = "
            SELECT c.id AS category_id, c.name AS category_name,
                   COALESCE(booking_totals.booking_count, 0) AS booking_count,
                   COALESCE(booking_totals.rooms_booked, 0) AS rooms_booked,
                   COALESCE(payment_totals.collected, 0.00) AS collected,
                   COALESCE(payment_totals.refunds, 0.00) AS refunds,
                   COALESCE(payment_totals.net_revenue, 0.00) AS net_revenue
            FROM room_categories c
            LEFT JOIN (
                SELECT r.category_id, COUNT(DISTINCT b.id) AS booking_count,
                       COUNT(DISTINCT r.id) AS rooms_booked
                FROM bookings b
                INNER JOIN rooms r ON r.id = b.room_id
                WHERE b.start_at >= :booking_from AND b.start_at < :booking_until
                  AND b.status NOT IN ('rejected', 'cancelled', 'no_show')
                GROUP BY r.category_id
            ) booking_totals ON booking_totals.category_id = c.id
            LEFT JOIN (
                SELECT r.category_id,
                       SUM(CASE WHEN p.type = 'refund' THEN 0.00 ELSE p.amount END) AS collected,
                       SUM(CASE WHEN p.type = 'refund' THEN p.amount ELSE 0.00 END) AS refunds,
                       SUM(CASE WHEN p.type = 'refund' THEN -p.amount ELSE p.amount END) AS net_revenue
                FROM payments p
                INNER JOIN bookings b ON b.id = p.booking_id
                INNER JOIN rooms r ON r.id = b.room_id
                WHERE p.created_at >= :payment_from AND p.created_at < :payment_until
                GROUP BY r.category_id
            ) payment_totals ON payment_totals.category_id = c.id
        ";
        $params = [
            'booking_from' => $from->format('Y-m-d 00:00:00'),
            'booking_until' => $to->modify('+1 day')->format('Y-m-d 00:00:00'),
            'payment_from' => $from->format('Y-m-d 00:00:00'),
            'payment_until' => $to->modify('+1 day')->format('Y-m-d 00:00:00'),
        ];
        if ($search !== '') {
            $sql .= ' WHERE c.name LIKE :category_search';
            $params['category_search'] = '%' . $search . '%';
        }
        $sorts = [
            'net_revenue' => 'Net revenue',
            'booking_count' => 'Bookings',
            'category_name' => 'Category',
            'rooms_booked' => 'Rooms booked',
        ];
        $sql .= ' ORDER BY ' . $this->orderBy($sort, $sorts, 'net_revenue', $direction);
        $query = $this->db->prepare($sql);
        $query->execute($params);

        return $this->result('Room category performance', [
            ['key' => 'category_name', 'label' => 'Category', 'type' => 'text'],
            ['key' => 'booking_count', 'label' => 'Bookings', 'type' => 'number'],
            ['key' => 'rooms_booked', 'label' => 'Rooms with bookings', 'type' => 'number'],
            ['key' => 'collected', 'label' => 'Recorded collections', 'type' => 'currency'],
            ['key' => 'refunds', 'label' => 'Recorded refunds', 'type' => 'currency'],
            ['key' => 'net_revenue', 'label' => 'Net recorded revenue', 'type' => 'currency'],
        ], $query->fetchAll(), $sorts, $sort, $direction);
    }

    private function bookingStatusEvents(
        string $status,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        string $search,
        string $sort,
        string $direction
    ): array {
        $sql = "
            SELECT b.reference, c.full_name AS customer_name, r.name AS room_name,
                   b.status, COALESCE(h.created_at, b.updated_at) AS changed_at,
                   h.reason
            FROM bookings b
            INNER JOIN customers c ON c.id = b.customer_id
            INNER JOIN rooms r ON r.id = b.room_id
            LEFT JOIN booking_status_history h
              ON h.id = (
                  SELECT MAX(h2.id)
                  FROM booking_status_history h2
                  WHERE h2.booking_id = b.id AND h2.status = :history_status
              )
            WHERE b.status = :booking_status
              AND COALESCE(h.created_at, b.updated_at) >= :date_from
              AND COALESCE(h.created_at, b.updated_at) < :date_until
        ";
        $params = [
            'history_status' => $status,
            'booking_status' => $status,
            'date_from' => $from->format('Y-m-d 00:00:00'),
            'date_until' => $to->modify('+1 day')->format('Y-m-d 00:00:00'),
        ];
        if ($search !== '') {
            $sql .= ' AND (b.reference LIKE :reference_search OR c.full_name LIKE :customer_search OR r.name LIKE :room_search)';
            $term = '%' . $search . '%';
            $params['reference_search'] = $term;
            $params['customer_search'] = $term;
            $params['room_search'] = $term;
        }
        $sorts = [
            'changed_at' => 'Status date',
            'customer_name' => 'Customer',
            'reference' => 'Booking reference',
        ];
        $sql .= ' ORDER BY ' . $this->orderBy($sort, $sorts, 'changed_at', $direction) . ' LIMIT 500';
        $query = $this->db->prepare($sql);
        $query->execute($params);

        return $this->result(ucfirst($status) . ' bookings', [
            ['key' => 'reference', 'label' => 'Booking reference', 'type' => 'text'],
            ['key' => 'customer_name', 'label' => 'Customer', 'type' => 'text'],
            ['key' => 'room_name', 'label' => 'Room', 'type' => 'text'],
            ['key' => 'changed_at', 'label' => 'Status date', 'type' => 'datetime'],
            ['key' => 'reason', 'label' => 'Reason', 'type' => 'text'],
        ], $query->fetchAll(), $sorts, $sort, $direction);
    }

    private function customerHistory(
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        string $search,
        string $sort,
        string $direction
    ): array {
        $sql = "
            SELECT c.full_name AS customer_name, c.email AS customer_email, c.phone AS customer_phone,
                   b.reference, b.start_at, b.end_at, b.status, b.guest_count, r.name AS room_name
            FROM bookings b
            INNER JOIN customers c ON c.id = b.customer_id
            INNER JOIN rooms r ON r.id = b.room_id
            WHERE b.start_at >= :date_from AND b.start_at < :date_until
        ";
        $params = $this->dateParams($from, $to);
        if ($search !== '') {
            $sql .= ' AND (c.full_name LIKE :name_search OR c.email LIKE :email_search OR c.phone LIKE :phone_search OR b.reference LIKE :reference_search)';
            $term = '%' . $search . '%';
            $params['name_search'] = $term;
            $params['email_search'] = $term;
            $params['phone_search'] = $term;
            $params['reference_search'] = $term;
        }
        $sorts = [
            'start_at' => 'Booking date',
            'customer_name' => 'Customer',
            'reference' => 'Booking reference',
            'status' => 'Status',
        ];
        $sql .= ' ORDER BY ' . $this->orderBy($sort, $sorts, 'start_at', $direction) . ' LIMIT 500';
        $query = $this->db->prepare($sql);
        $query->execute($params);

        return $this->result('Customer booking history', [
            ['key' => 'customer_name', 'label' => 'Customer', 'type' => 'text'],
            ['key' => 'customer_email', 'label' => 'Email', 'type' => 'text'],
            ['key' => 'customer_phone', 'label' => 'Phone', 'type' => 'text'],
            ['key' => 'reference', 'label' => 'Booking reference', 'type' => 'text'],
            ['key' => 'room_name', 'label' => 'Room', 'type' => 'text'],
            ['key' => 'start_at', 'label' => 'Start', 'type' => 'datetime'],
            ['key' => 'end_at', 'label' => 'End', 'type' => 'datetime'],
            ['key' => 'guest_count', 'label' => 'Guests', 'type' => 'number'],
            ['key' => 'status', 'label' => 'Status', 'type' => 'status'],
        ], $query->fetchAll(), $sorts, $sort, $direction);
    }

    private function extensions(
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        string $search,
        string $sort,
        string $direction,
        bool $includeFees
    ): array {
        $feeColumn = $includeFees ? 'se.fee' : 'NULL';
        $sql = "
            SELECT b.reference, c.full_name AS customer_name, r.name AS room_name,
                   se.minutes, {$feeColumn} AS fee, u.full_name AS approved_by,
                   se.created_at
            FROM session_extensions se
            INNER JOIN room_sessions rs ON rs.id = se.session_id
            INNER JOIN bookings b ON b.id = rs.booking_id
            INNER JOIN customers c ON c.id = b.customer_id
            INNER JOIN rooms r ON r.id = rs.room_id
            INNER JOIN users u ON u.id = se.approved_by
            WHERE se.created_at >= :date_from AND se.created_at < :date_until
        ";
        $params = $this->dateParams($from, $to);
        if ($search !== '') {
            $sql .= ' AND (b.reference LIKE :reference_search OR c.full_name LIKE :customer_search OR r.name LIKE :room_search)';
            $term = '%' . $search . '%';
            $params['reference_search'] = $term;
            $params['customer_search'] = $term;
            $params['room_search'] = $term;
        }
        $sorts = [
            'created_at' => 'Approved date',
            'minutes' => 'Minutes',
            'customer_name' => 'Customer',
            'room_name' => 'Room',
        ];
        $sql .= ' ORDER BY ' . $this->orderBy($sort, $sorts, 'created_at', $direction) . ' LIMIT 500';
        $query = $this->db->prepare($sql);
        $query->execute($params);
        $columns = [
            ['key' => 'reference', 'label' => 'Booking reference', 'type' => 'text'],
            ['key' => 'customer_name', 'label' => 'Customer', 'type' => 'text'],
            ['key' => 'room_name', 'label' => 'Room', 'type' => 'text'],
            ['key' => 'minutes', 'label' => 'Additional minutes', 'type' => 'number'],
        ];
        if ($includeFees) {
            $columns[] = ['key' => 'fee', 'label' => 'Fee', 'type' => 'currency'];
        }
        $columns[] = ['key' => 'approved_by', 'label' => 'Approved by', 'type' => 'text'];
        $columns[] = ['key' => 'created_at', 'label' => 'Approved date', 'type' => 'datetime'];

        return $this->result('Session extension report', $columns, $query->fetchAll(), $sorts, $sort, $direction);
    }

    private function cleaning(
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        string $search,
        string $sort,
        string $direction
    ): array {
        $sql = "
            SELECT r.name AS room_name, r.code AS room_code, cl.started_at, cl.finished_at,
                   u.full_name AS finished_by,
                   CASE WHEN cl.finished_at IS NULL THEN NULL
                        ELSE TIMESTAMPDIFF(MINUTE, cl.started_at, cl.finished_at)
                   END AS duration_minutes
            FROM cleaning_logs cl
            INNER JOIN rooms r ON r.id = cl.room_id
            LEFT JOIN users u ON u.id = cl.finished_by
            WHERE cl.started_at >= :date_from AND cl.started_at < :date_until
        ";
        $params = $this->dateParams($from, $to);
        if ($search !== '') {
            $sql .= ' AND (r.name LIKE :room_search OR r.code LIKE :code_search OR u.full_name LIKE :staff_search)';
            $term = '%' . $search . '%';
            $params['room_search'] = $term;
            $params['code_search'] = $term;
            $params['staff_search'] = $term;
        }
        $sorts = [
            'started_at' => 'Started',
            'duration_minutes' => 'Duration',
            'room_name' => 'Room',
            'finished_by' => 'Finished by',
        ];
        $sql .= ' ORDER BY ' . $this->orderBy($sort, $sorts, 'started_at', $direction) . ' LIMIT 500';
        $query = $this->db->prepare($sql);
        $query->execute($params);

        return $this->result('Cleaning activity report', [
            ['key' => 'room_name', 'label' => 'Room', 'type' => 'text'],
            ['key' => 'room_code', 'label' => 'Room code', 'type' => 'text'],
            ['key' => 'started_at', 'label' => 'Started', 'type' => 'datetime'],
            ['key' => 'finished_at', 'label' => 'Finished', 'type' => 'datetime'],
            ['key' => 'duration_minutes', 'label' => 'Duration (minutes)', 'type' => 'number'],
            ['key' => 'finished_by', 'label' => 'Finished by', 'type' => 'text'],
        ], $query->fetchAll(), $sorts, $sort, $direction);
    }

    private function maintenance(
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        string $search,
        string $sort,
        string $direction
    ): array {
        $sql = "
            SELECT r.name AS room_name, r.code AS room_code, m.issue, m.start_at, m.end_at,
                   m.status, u.full_name AS reported_by
            FROM maintenance m
            INNER JOIN rooms r ON r.id = m.room_id
            INNER JOIN users u ON u.id = m.reported_by
            WHERE m.start_at >= :date_from AND m.start_at < :date_until
        ";
        $params = $this->dateParams($from, $to);
        if ($search !== '') {
            $sql .= ' AND (r.name LIKE :room_search OR r.code LIKE :code_search OR m.issue LIKE :issue_search OR u.full_name LIKE :staff_search)';
            $term = '%' . $search . '%';
            $params['room_search'] = $term;
            $params['code_search'] = $term;
            $params['issue_search'] = $term;
            $params['staff_search'] = $term;
        }
        $sorts = [
            'start_at' => 'Start date',
            'status' => 'Status',
            'room_name' => 'Room',
            'reported_by' => 'Reported by',
        ];
        $sql .= ' ORDER BY ' . $this->orderBy($sort, $sorts, 'start_at', $direction) . ' LIMIT 500';
        $query = $this->db->prepare($sql);
        $query->execute($params);

        return $this->result('Maintenance activity report', [
            ['key' => 'room_name', 'label' => 'Room', 'type' => 'text'],
            ['key' => 'room_code', 'label' => 'Room code', 'type' => 'text'],
            ['key' => 'issue', 'label' => 'Description', 'type' => 'text'],
            ['key' => 'start_at', 'label' => 'Start date', 'type' => 'datetime'],
            ['key' => 'end_at', 'label' => 'End date', 'type' => 'datetime'],
            ['key' => 'status', 'label' => 'Status', 'type' => 'status'],
            ['key' => 'reported_by', 'label' => 'Responsible staff', 'type' => 'text'],
        ], $query->fetchAll(), $sorts, $sort, $direction);
    }

    private function dateParams(
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        string $fromKey = 'date_from',
        string $untilKey = 'date_until',
        string $time = '00:00:00'
    ): array {
        return [
            $fromKey => $from->format('Y-m-d') . ' ' . $time,
            $untilKey => $to->modify('+1 day')->format('Y-m-d') . ' ' . $time,
        ];
    }

    private function bookingSearch(string $search, array &$params): string
    {
        if ($search === '') {
            return '';
        }

        $term = '%' . $search . '%';
        $params['reference_search'] = $term;
        $params['customer_search'] = $term;

        return ' AND (b.reference LIKE :reference_search OR c.full_name LIKE :customer_search)';
    }

    private function paymentSearch(string $search, array &$params): string
    {
        if ($search === '') {
            return '';
        }

        $term = '%' . $search . '%';
        $params['receipt_search'] = $term;
        $params['reference_search'] = $term;
        $params['customer_search'] = $term;

        return ' AND (p.receipt_no LIKE :receipt_search OR b.reference LIKE :reference_search OR c.full_name LIKE :customer_search)';
    }

    private function orderBy(string $requested, array $sorts, string $default, string $direction): string
    {
        $key = array_key_exists($requested, $sorts) ? $requested : $default;
        $order = strtoupper($direction) === 'ASC' ? 'ASC' : 'DESC';

        return $key . ' ' . $order;
    }

    private function result(
        string $title,
        array $columns,
        array $rows,
        array $sorts,
        string $sort,
        string $direction
    ): array {
        $sortKey = array_key_exists($sort, $sorts) ? $sort : (string) array_key_first($sorts);

        return [
            'title' => $title,
            'columns' => $columns,
            'rows' => $rows,
            'sorts' => $sorts,
            'sort' => $sortKey,
            'direction' => strtoupper($direction) === 'ASC' ? 'ASC' : 'DESC',
        ];
    }
}
