<?php

declare(strict_types=1);

final class PaymentRepository
{
    private const PAYMENT_TYPES = ['deposit', 'payment', 'refund'];
    private const PAYMENT_METHODS = ['cash', 'gcash', 'card', 'bank'];

    public function __construct(private PDO $db)
    {
    }

    public function newReceiptNumber(): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $receiptNumber = 'RCT-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
            $query = $this->db->prepare("
                SELECT COUNT(*) FROM payments WHERE receipt_no = :receipt_no
            ");
            $query->execute(['receipt_no' => $receiptNumber]);
            if ((int) $query->fetchColumn() === 0) {
                return $receiptNumber;
            }
        }

        throw new RuntimeException('Unable to generate a unique receipt number.');
    }

    public function searchBookings(array $filters): array
    {
        $sql = "
            SELECT b.id AS booking_id, b.reference, b.status AS booking_status,
                   b.start_at, b.end_at, c.full_name AS customer_name,
                   r.name AS room_name, r.code AS room_code,
                   i.id AS invoice_id, i.invoice_no, i.total AS invoice_total,
                   COALESCE(payment_totals.collected_total, 0.00) AS collected_total,
                   COALESCE(payment_totals.refunded_total, 0.00) AS refunded_total
            FROM bookings b
            INNER JOIN customers c ON c.id = b.customer_id
            INNER JOIN rooms r ON r.id = b.room_id
            LEFT JOIN invoices i ON i.booking_id = b.id
            LEFT JOIN (
                SELECT booking_id,
                       SUM(CASE WHEN type = 'refund' THEN 0.00 ELSE amount END) AS collected_total,
                       SUM(CASE WHEN type = 'refund' THEN amount ELSE 0.00 END) AS refunded_total
                FROM payments
                GROUP BY booking_id
            ) payment_totals ON payment_totals.booking_id = b.id
            WHERE 1 = 1
        ";
        $params = [];
        if ($filters['reference'] !== '') {
            $sql .= ' AND b.reference LIKE :reference';
            $params['reference'] = '%' . $filters['reference'] . '%';
        }
        if ($filters['customer'] !== '') {
            $sql .= ' AND c.full_name LIKE :customer';
            $params['customer'] = '%' . $filters['customer'] . '%';
        }
        $sql .= ' ORDER BY b.created_at DESC, b.id DESC LIMIT 200';

        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        $bookings = $statement->fetchAll();

        foreach ($bookings as &$booking) {
            $booking['net_paid_cents'] = self::moneyToCents((string) $booking['collected_total'])
                - self::moneyToCents((string) $booking['refunded_total']);
            $booking['invoice_total_cents'] = $booking['invoice_total'] === null
                ? null
                : self::moneyToCents((string) $booking['invoice_total']);
            $booking['outstanding_cents'] = $booking['invoice_total_cents'] === null
                ? null
                : max(0, $booking['invoice_total_cents'] - $booking['net_paid_cents']);
            $booking['credit_cents'] = $booking['invoice_total_cents'] === null
                ? 0
                : max(0, $booking['net_paid_cents'] - $booking['invoice_total_cents']);
        }
        unset($booking);

        return $bookings;
    }

    public function booking(int $bookingId): ?array
    {
        $statement = $this->db->prepare("
            SELECT b.id AS booking_id, b.reference, b.status AS booking_status,
                   b.start_at, b.end_at, c.full_name AS customer_name,
                   c.email AS customer_email, c.phone AS customer_phone,
                   r.name AS room_name, r.code AS room_code,
                   i.id AS invoice_id, i.invoice_no, i.total AS invoice_total,
                   COALESCE(payment_totals.collected_total, 0.00) AS collected_total,
                   COALESCE(payment_totals.refunded_total, 0.00) AS refunded_total
            FROM bookings b
            INNER JOIN customers c ON c.id = b.customer_id
            INNER JOIN rooms r ON r.id = b.room_id
            LEFT JOIN invoices i ON i.booking_id = b.id
            LEFT JOIN (
                SELECT booking_id,
                       SUM(CASE WHEN type = 'refund' THEN 0.00 ELSE amount END) AS collected_total,
                       SUM(CASE WHEN type = 'refund' THEN amount ELSE 0.00 END) AS refunded_total
                FROM payments
                GROUP BY booking_id
            ) payment_totals ON payment_totals.booking_id = b.id
            WHERE b.id = :booking_id
        ");
        $statement->execute(['booking_id' => $bookingId]);
        $booking = $statement->fetch();
        if (!$booking) {
            return null;
        }

        $booking['net_paid_cents'] = self::moneyToCents((string) $booking['collected_total'])
            - self::moneyToCents((string) $booking['refunded_total']);
        $booking['invoice_total_cents'] = $booking['invoice_total'] === null
            ? null
            : self::moneyToCents((string) $booking['invoice_total']);
        $booking['outstanding_cents'] = $booking['invoice_total_cents'] === null
            ? null
            : max(0, $booking['invoice_total_cents'] - $booking['net_paid_cents']);
        $booking['credit_cents'] = $booking['invoice_total_cents'] === null
            ? 0
            : max(0, $booking['net_paid_cents'] - $booking['invoice_total_cents']);

        return $booking;
    }

    public function history(array $filters): array
    {
        $sql = "
            SELECT p.id, p.receipt_no, p.booking_id, p.type, p.method, p.amount,
                   p.external_ref, p.created_at, b.reference,
                   c.full_name AS customer_name, u.full_name AS received_by_name
            FROM payments p
            INNER JOIN bookings b ON b.id = p.booking_id
            INNER JOIN customers c ON c.id = b.customer_id
            INNER JOIN users u ON u.id = p.received_by
            WHERE 1 = 1
        ";
        $params = [];
        if ($filters['reference'] !== '') {
            $sql .= ' AND b.reference LIKE :reference';
            $params['reference'] = '%' . $filters['reference'] . '%';
        }
        if ($filters['customer'] !== '') {
            $sql .= ' AND c.full_name LIKE :customer';
            $params['customer'] = '%' . $filters['customer'] . '%';
        }
        if (in_array($filters['type'], self::PAYMENT_TYPES, true)) {
            $sql .= ' AND p.type = :type';
            $params['type'] = $filters['type'];
        }
        if (in_array($filters['method'], self::PAYMENT_METHODS, true)) {
            $sql .= ' AND p.method = :method';
            $params['method'] = $filters['method'];
        }
        $sql .= ' ORDER BY p.created_at DESC, p.id DESC LIMIT 300';

        $statement = $this->db->prepare($sql);
        $statement->execute($params);

        return $statement->fetchAll();
    }

    public function receipt(int $paymentId): ?array
    {
        $statement = $this->db->prepare("
            SELECT p.id, p.receipt_no, p.booking_id, p.type, p.method, p.amount,
                   p.external_ref, p.created_at, u.full_name AS received_by_name,
                   b.reference, b.status AS booking_status, c.full_name AS customer_name,
                   c.email AS customer_email, c.phone AS customer_phone,
                   r.name AS room_name, r.code AS room_code,
                   i.id AS invoice_id, i.invoice_no, i.total AS invoice_total,
                   COALESCE(payment_totals.collected_total, 0.00) AS collected_total,
                   COALESCE(payment_totals.refunded_total, 0.00) AS refunded_total
            FROM payments p
            INNER JOIN bookings b ON b.id = p.booking_id
            INNER JOIN customers c ON c.id = b.customer_id
            INNER JOIN rooms r ON r.id = b.room_id
            INNER JOIN users u ON u.id = p.received_by
            LEFT JOIN invoices i ON i.booking_id = b.id
            LEFT JOIN (
                SELECT booking_id,
                       SUM(CASE WHEN type = 'refund' THEN 0.00 ELSE amount END) AS collected_total,
                       SUM(CASE WHEN type = 'refund' THEN amount ELSE 0.00 END) AS refunded_total
                FROM payments
                GROUP BY booking_id
            ) payment_totals ON payment_totals.booking_id = b.id
            WHERE p.id = :payment_id
        ");
        $statement->execute(['payment_id' => $paymentId]);
        $payment = $statement->fetch();
        if (!$payment) {
            return null;
        }

        $payment['net_paid_cents'] = self::moneyToCents((string) $payment['collected_total'])
            - self::moneyToCents((string) $payment['refunded_total']);
        $payment['invoice_total_cents'] = $payment['invoice_total'] === null
            ? null
            : self::moneyToCents((string) $payment['invoice_total']);
        $payment['outstanding_cents'] = $payment['invoice_total_cents'] === null
            ? null
            : max(0, $payment['invoice_total_cents'] - $payment['net_paid_cents']);
        $payment['credit_cents'] = $payment['invoice_total_cents'] === null
            ? 0
            : max(0, $payment['net_paid_cents'] - $payment['invoice_total_cents']);

        return $payment;
    }

    public function record(
        int $bookingId,
        int $actorId,
        string $receiptNumber,
        string $type,
        string $method,
        string $amountInput,
        string $externalReference = '',
        string $refundReason = ''
    ): array {
        if ($bookingId < 1 || $actorId < 1) {
            throw new InvalidArgumentException('A valid booking and active staff account are required.');
        }
        if (!in_array($type, self::PAYMENT_TYPES, true)) {
            throw new DomainException('Select a supported payment type.');
        }
        if (!in_array($method, self::PAYMENT_METHODS, true)) {
            throw new DomainException('Select a supported payment method.');
        }
        if (!preg_match('/^RCT-\d{6}-[A-F0-9]{8}$/', $receiptNumber)) {
            throw new DomainException('The receipt token is invalid. Reload the payment form and try again.');
        }

        $amountCents = self::inputMoneyToCents($amountInput);
        if ($amountCents < 1) {
            throw new DomainException('Payment amount must be greater than zero.');
        }
        $externalReference = trim($externalReference);
        if (mb_strlen($externalReference) > 60) {
            throw new DomainException('Transaction reference cannot exceed 60 characters.');
        }
        $externalReference = $externalReference === '' ? null : $externalReference;
        $refundReason = trim($refundReason);
        if ($type === 'refund' && ($refundReason === '' || mb_strlen($refundReason) > 1000)) {
            throw new DomainException('A refund reason of no more than 1,000 characters is required.');
        }

        $this->db->beginTransaction();
        try {
            $actorQuery = $this->db->prepare("
                SELECT r.name
                FROM users u
                INNER JOIN roles r ON r.id = u.role_id
                WHERE u.id = :user_id AND u.status = 'active'
            ");
            $actorQuery->execute(['user_id' => $actorId]);
            $actorRole = $actorQuery->fetchColumn();
            if (!in_array($actorRole, ['staff', 'manager'], true)) {
                throw new DomainException('An active staff or manager account is required to record payments.');
            }
            if ($type === 'refund' && $actorRole !== 'manager') {
                throw new DomainException('Only an active manager can record a refund.');
            }

            $bookingQuery = $this->db->prepare("
                SELECT id, reference
                FROM bookings
                WHERE id = :booking_id
                FOR UPDATE
            ");
            $bookingQuery->execute(['booking_id' => $bookingId]);
            $booking = $bookingQuery->fetch();
            if (!$booking) {
                throw new DomainException('The selected booking could not be found.');
            }

            $existingQuery = $this->db->prepare("
                SELECT id, booking_id, type, method, amount, external_ref, received_by
                FROM payments
                WHERE receipt_no = :receipt_no
                FOR UPDATE
            ");
            $existingQuery->execute(['receipt_no' => $receiptNumber]);
            $existing = $existingQuery->fetch();
            if ($existing) {
                $sameSubmission = (int) $existing['booking_id'] === $bookingId
                    && $existing['type'] === $type
                    && $existing['method'] === $method
                    && self::moneyToCents((string) $existing['amount']) === $amountCents
                    && $existing['external_ref'] === $externalReference
                    && (int) $existing['received_by'] === $actorId;
                if (!$sameSubmission) {
                    throw new DomainException('This receipt token has already been used for a different payment. Reload the form.');
                }

                $this->db->commit();

                return ['id' => (int) $existing['id'], 'duplicate' => true];
            }

            if ($type === 'refund') {
                $collectedCents = $this->netCollectionsCents($bookingId);
                if ($amountCents > $collectedCents) {
                    throw new DomainException(
                        'Refund amount cannot exceed the booking’s net amount collected (₱'
                        . self::formatCents(max(0, $collectedCents)) . ').'
                    );
                }
            }

            $insert = $this->db->prepare("
                INSERT INTO payments (
                    receipt_no, booking_id, type, method, amount, external_ref, received_by
                ) VALUES (
                    :receipt_no, :booking_id, :type, :method, :amount, :external_ref, :received_by
                )
            ");
            $insert->execute([
                'receipt_no' => $receiptNumber,
                'booking_id' => $bookingId,
                'type' => $type,
                'method' => $method,
                'amount' => self::formatCents($amountCents),
                'external_ref' => $externalReference,
                'received_by' => $actorId,
            ]);
            $paymentId = (int) $this->db->lastInsertId();

            $details = ucfirst($type) . ' of ₱' . self::formatCents($amountCents)
                . ' via ' . strtoupper($method) . ' recorded for booking ' . $booking['reference']
                . ' with receipt ' . $receiptNumber . '.';
            $audit = $this->db->prepare("
                INSERT INTO audit_logs (user_id, action, entity, entity_id, details)
                VALUES (:user_id, :action, 'payment', :entity_id, :details)
            ");
            $audit->execute([
                'user_id' => $actorId,
                'action' => $type === 'refund' ? 'payment_refunded' : 'payment_recorded',
                'entity_id' => $paymentId,
                'details' => $details,
            ]);

            $this->db->commit();

            return ['id' => $paymentId, 'duplicate' => false];
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            if ($exception instanceof PDOException
                && (int) ($exception->errorInfo[1] ?? 0) === 1062
            ) {
                throw new DomainException(
                    'This receipt number has already been used. Reload the payment form for a new receipt.',
                    0,
                    $exception
                );
            }

            throw $exception;
        }
    }

    private function netCollectionsCents(int $bookingId): int
    {
        $statement = $this->db->prepare("
            SELECT type, amount
            FROM payments
            WHERE booking_id = :booking_id
            ORDER BY id
            FOR UPDATE
        ");
        $statement->execute(['booking_id' => $bookingId]);

        $netCents = 0;
        foreach ($statement->fetchAll() as $payment) {
            $amountCents = self::moneyToCents((string) $payment['amount']);
            $netCents += $payment['type'] === 'refund'
                ? -$amountCents
                : $amountCents;
        }

        return $netCents;
    }

    private static function inputMoneyToCents(string $value): int
    {
        $value = trim($value);
        if (!preg_match('/^(?:0|[1-9]\d{0,7})(?:\.\d{1,2})?$/', $value)) {
            throw new DomainException('Enter an amount with no more than two decimal places.');
        }

        return self::moneyToCents($value);
    }

    private static function moneyToCents(string $value): int
    {
        $value = trim($value);
        if (!preg_match('/^(?:0|[1-9]\d{0,13})(?:\.\d{1,2})?$/', $value)) {
            throw new DomainException('A stored payment amount is outside the supported currency format.');
        }
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');

        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }

    private static function formatCents(int $cents): string
    {
        $whole = intdiv(abs($cents), 100);
        $fraction = abs($cents) % 100;
        $formatted = $whole . '.' . str_pad((string) $fraction, 2, '0', STR_PAD_LEFT);

        return $cents < 0 ? '-' . $formatted : $formatted;
    }
}
