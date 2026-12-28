<?php

declare(strict_types=1);

final class InvoiceRepository
{
    public function __construct(private PDO $db)
    {
    }

    public function completedBookingsWithoutInvoices(): array
    {
        return $this->db->query("
            SELECT b.id AS booking_id, b.reference, b.start_at, b.end_at, b.quoted_rate,
                   c.full_name AS customer_name, r.name AS room_name, r.code AS room_code,
                   p.name AS package_name, rs.checked_in_at, rs.started_at, rs.scheduled_end,
                   rs.ended_at
            FROM bookings b
            INNER JOIN customers c ON c.id = b.customer_id
            INNER JOIN rooms r ON r.id = b.room_id
            INNER JOIN room_sessions rs ON rs.booking_id = b.id
            LEFT JOIN packages p ON p.id = b.package_id
            LEFT JOIN invoices i ON i.booking_id = b.id
            WHERE b.status = 'completed'
              AND rs.ended_at IS NOT NULL
              AND i.id IS NULL
            ORDER BY rs.ended_at DESC, b.id DESC
            LIMIT 200
        ")->fetchAll();
    }

    public function recentInvoices(): array
    {
        $invoices = $this->db->query("
            SELECT i.id, i.invoice_no, i.booking_id, i.subtotal, i.discount, i.tax,
                   i.total, i.status, i.created_at, b.reference,
                   c.full_name AS customer_name,
                   COALESCE(payment_totals.collected_total, 0.00) AS collected_total,
                   COALESCE(payment_totals.refunded_total, 0.00) AS refunded_total
            FROM invoices i
            INNER JOIN bookings b ON b.id = i.booking_id
            INNER JOIN customers c ON c.id = b.customer_id
            LEFT JOIN (
                SELECT booking_id,
                       SUM(CASE WHEN type = 'refund' THEN 0.00 ELSE amount END) AS collected_total,
                       SUM(CASE WHEN type = 'refund' THEN amount ELSE 0.00 END) AS refunded_total
                FROM payments
                GROUP BY booking_id
            ) payment_totals ON payment_totals.booking_id = b.id
            ORDER BY i.created_at DESC, i.id DESC
            LIMIT 200
        ")->fetchAll();

        foreach ($invoices as &$invoice) {
            $invoice['subtotal_cents'] = self::moneyToCents((string) $invoice['subtotal']);
            $invoice['discount_cents'] = self::moneyToCents((string) $invoice['discount']);
            $invoice['tax_cents'] = self::moneyToCents((string) $invoice['tax']);
            $invoice['total_cents'] = self::moneyToCents((string) $invoice['total']);
            $invoice['net_paid_cents'] = self::moneyToCents((string) $invoice['collected_total'])
                - self::moneyToCents((string) $invoice['refunded_total']);
            $this->setCurrentPaymentSummary($invoice);
        }
        unset($invoice);

        return $invoices;
    }

    public function invoice(int $invoiceId): ?array
    {
        $statement = $this->db->prepare("
            SELECT i.*, b.reference, b.status AS booking_status, b.start_at, b.end_at,
                   b.quoted_rate, c.full_name AS customer_name, c.email AS customer_email,
                   c.phone AS customer_phone, r.name AS room_name, r.code AS room_code,
                   p.name AS package_name, rs.checked_in_at, rs.started_at,
                   rs.scheduled_end, rs.ended_at, approver.full_name AS discount_approver
            FROM invoices i
            INNER JOIN bookings b ON b.id = i.booking_id
            INNER JOIN customers c ON c.id = b.customer_id
            INNER JOIN rooms r ON r.id = b.room_id
            LEFT JOIN room_sessions rs ON rs.booking_id = b.id
            LEFT JOIN packages p ON p.id = b.package_id
            LEFT JOIN users approver ON approver.id = i.discount_approved_by
            WHERE i.id = :invoice_id
        ");
        $statement->execute(['invoice_id' => $invoiceId]);
        $invoice = $statement->fetch();
        if (!$invoice) {
            return null;
        }

        $invoice['subtotal_cents'] = self::moneyToCents((string) $invoice['subtotal']);
        $invoice['discount_cents'] = self::moneyToCents((string) $invoice['discount']);
        $invoice['tax_cents'] = self::moneyToCents((string) $invoice['tax']);
        $invoice['total_cents'] = self::moneyToCents((string) $invoice['total']);
        $invoice['net_paid_cents'] = $this->netPaymentsCents((int) $invoice['booking_id']);
        $this->setCurrentPaymentSummary($invoice);

        $items = $this->db->prepare("
            SELECT id, type, description, quantity, unit_price, amount
            FROM invoice_items
            WHERE invoice_id = :invoice_id
            ORDER BY id
        ");
        $items->execute(['invoice_id' => $invoiceId]);
        $invoice['items'] = $items->fetchAll();

        $payments = $this->db->prepare("
            SELECT p.receipt_no, p.type, p.method, p.amount, p.external_ref,
                   p.created_at, u.full_name AS receiver_name
            FROM payments p
            INNER JOIN users u ON u.id = p.received_by
            WHERE p.booking_id = :booking_id
            ORDER BY p.created_at, p.id
        ");
        $payments->execute(['booking_id' => (int) $invoice['booking_id']]);
        $invoice['payments'] = $payments->fetchAll();

        $discountReason = $this->db->prepare("
            SELECT details
            FROM audit_logs
            WHERE entity = 'invoice'
              AND entity_id = :invoice_id
              AND action = 'invoice_discount_approved'
            ORDER BY id DESC
            LIMIT 1
        ");
        $discountReason->execute(['invoice_id' => $invoiceId]);
        $invoice['discount_audit_details'] = $discountReason->fetchColumn() ?: null;

        return $invoice;
    }

    public function generate(
        int $bookingId,
        int $actorId,
        string $discountInput = '0',
        string $discountReason = ''
    ): int {
        if ($bookingId < 1 || $actorId < 1) {
            throw new InvalidArgumentException('A valid booking and active staff account are required.');
        }

        $discountCents = self::inputMoneyToCents($discountInput);
        $discountReason = trim($discountReason);

        $this->db->beginTransaction();
        try {
            $bookingQuery = $this->db->prepare("
                SELECT id, reference, customer_id, room_id, package_id, start_at, end_at,
                       quoted_rate, status
                FROM bookings
                WHERE id = :booking_id
                FOR UPDATE
            ");
            $bookingQuery->execute(['booking_id' => $bookingId]);
            $booking = $bookingQuery->fetch();
            if (!$booking || $booking['status'] !== 'completed') {
                throw new DomainException('Invoices can only be generated for completed bookings.');
            }

            $existingInvoice = $this->db->prepare("
                SELECT id
                FROM invoices
                WHERE booking_id = :booking_id
                FOR UPDATE
            ");
            $existingInvoice->execute(['booking_id' => $bookingId]);
            if ($existingInvoice->fetchColumn() !== false) {
                throw new DomainException('An invoice already exists for this booking.');
            }

            $sessionQuery = $this->db->prepare("
                SELECT id, room_id, checked_in_at, started_at, scheduled_end, ended_at
                FROM room_sessions
                WHERE booking_id = :booking_id
                FOR UPDATE
            ");
            $sessionQuery->execute(['booking_id' => $bookingId]);
            $session = $sessionQuery->fetch();
            if (!$session || $session['ended_at'] === null) {
                throw new DomainException('A completed room session is required to generate an invoice.');
            }
            if ($session['scheduled_end'] === null) {
                throw new DomainException('The completed session has no scheduled end time for overtime calculation.');
            }
            if ((int) $session['room_id'] !== (int) $booking['room_id']) {
                throw new DomainException('The completed session room does not match the booking.');
            }

            $roomQuery = $this->db->prepare("
                SELECT id, name, hourly_rate, extension_rate
                FROM rooms
                WHERE id = :room_id
                FOR UPDATE
            ");
            $roomQuery->execute(['room_id' => (int) $booking['room_id']]);
            $room = $roomQuery->fetch();
            if (!$room) {
                throw new DomainException('The room for this booking could not be found.');
            }

            $extensionQuery = $this->db->prepare("
                SELECT id, minutes, fee
                FROM session_extensions
                WHERE session_id = :session_id
                ORDER BY id
                FOR UPDATE
            ");
            $extensionQuery->execute(['session_id' => (int) $session['id']]);
            $extensions = $extensionQuery->fetchAll();
            $extensionMinutes = 0;
            foreach ($extensions as $extension) {
                $extensionMinutes += (int) $extension['minutes'];
            }

            $actualStart = new DateTimeImmutable($session['started_at'] ?: $session['checked_in_at']);
            $actualEnd = new DateTimeImmutable($session['ended_at']);
            $finalScheduledEnd = new DateTimeImmutable($session['scheduled_end']);
            $bookingStart = new DateTimeImmutable($booking['start_at']);
            $bookingEnd = new DateTimeImmutable($booking['end_at']);
            $originalScheduledEnd = $finalScheduledEnd->modify('-' . $extensionMinutes . ' minutes');

            $actualStartSeconds = $actualStart->getTimestamp();
            $actualEndSeconds = $actualEnd->getTimestamp();
            $bookingStartSeconds = $bookingStart->getTimestamp();
            $bookingEndSeconds = $bookingEnd->getTimestamp();
            $originalEndSeconds = $originalScheduledEnd->getTimestamp();
            $finalEndSeconds = $finalScheduledEnd->getTimestamp();

            if ($actualEndSeconds < $actualStartSeconds
                || $originalEndSeconds < $bookingStartSeconds
                || $finalEndSeconds < $originalEndSeconds
                || $bookingEndSeconds !== $finalEndSeconds
            ) {
                throw new DomainException('The booking or session timestamps are inconsistent.');
            }

            $items = [];
            $hourlyRateCents = self::moneyToCents((string) $room['hourly_rate']);
            if ($booking['package_id'] !== null) {
                $packageNameQuery = $this->db->prepare("
                    SELECT name, duration_minutes FROM packages WHERE id = :package_id
                ");
                $packageNameQuery->execute(['package_id' => (int) $booking['package_id']]);
                $package = $packageNameQuery->fetch();
                if (!$package) {
                    throw new DomainException('The package for this booking could not be found.');
                }

                $packageCents = self::moneyToCents((string) $booking['quoted_rate']);
                $items[] = $this->lineItem(
                    'package',
                    'Package: ' . $package['name'] . ' (' . (int) $package['duration_minutes']
                        . ' minutes; saved quote ₱' . self::formatCents($packageCents) . ')',
                    $packageCents
                );
            } else {
                $baseStartSeconds = max($actualStartSeconds, $bookingStartSeconds);
                $baseEndSeconds = min($actualEndSeconds, $originalEndSeconds);
                $baseDurationSeconds = max(0, $baseEndSeconds - $baseStartSeconds);
                if ($baseDurationSeconds > 0) {
                    $roomChargeCents = self::proratedCents($hourlyRateCents, $baseDurationSeconds);
                    $items[] = $this->lineItem(
                        'room',
                        'Room use: ' . self::durationLabel($baseDurationSeconds)
                            . ' at ₱' . self::formatCents($hourlyRateCents) . '/hour',
                        $roomChargeCents
                    );
                }
            }

            foreach ($extensions as $extension) {
                $feeCents = self::moneyToCents((string) $extension['fee']);
                $extensionRateCents = self::moneyToCents((string) $room['extension_rate']);
                $items[] = $this->lineItem(
                    'extension',
                    'Approved extension: ' . (int) $extension['minutes'] . ' minutes at ₱'
                        . self::formatCents($extensionRateCents) . '/hour; stored approved fee ₱'
                        . self::formatCents($feeCents),
                    $feeCents
                );
            }

            $overtimeStartSeconds = max($actualStartSeconds, $finalEndSeconds);
            $overtimeSeconds = max(0, $actualEndSeconds - $overtimeStartSeconds);
            if ($overtimeSeconds > 0) {
                $extensionRateCents = self::moneyToCents((string) $room['extension_rate']);
                $overtimeCents = self::proratedCents($extensionRateCents, $overtimeSeconds);
                $items[] = $this->lineItem(
                    'overtime',
                    'Overtime: ' . self::durationLabel($overtimeSeconds)
                        . ' at ₱' . self::formatCents($extensionRateCents) . '/hour',
                    $overtimeCents
                );
            }

            $subtotalCents = 0;
            foreach ($items as $item) {
                $subtotalCents += $item['amount_cents'];
            }
            if ($discountCents > $subtotalCents) {
                throw new DomainException('The discount cannot exceed the invoice subtotal.');
            }

            $discountApproverId = null;
            if ($discountCents > 0) {
                if ($discountReason === '' || mb_strlen($discountReason) > 1000) {
                    throw new DomainException('A discount reason of no more than 1,000 characters is required.');
                }
                $this->requireManager($actorId);
                $discountApproverId = $actorId;
            }

            $totalCents = $subtotalCents - $discountCents;
            $netPaidCents = $this->netPaymentsCents((int) $booking['id'], true);
            $invoiceStatus = self::paymentStatus($totalCents, $netPaidCents);
            $invoiceInsert = $this->db->prepare("
                INSERT INTO invoices (
                    invoice_no, booking_id, subtotal, discount, discount_approved_by,
                    tax, total, status
                ) VALUES (
                    :invoice_no, :booking_id, :subtotal, :discount, :discount_approved_by,
                    0.00, :total, :status
                )
            ");
            $invoiceNumber = '';
            for ($attempt = 0; $attempt < 5; $attempt++) {
                $invoiceNumber = $this->newInvoiceNumber();
                try {
                    $invoiceInsert->execute([
                        'invoice_no' => $invoiceNumber,
                        'booking_id' => $bookingId,
                        'subtotal' => self::formatCents($subtotalCents),
                        'discount' => self::formatCents($discountCents),
                        'discount_approved_by' => $discountApproverId,
                        'total' => self::formatCents($totalCents),
                        'status' => $invoiceStatus,
                    ]);
                    break;
                } catch (PDOException $exception) {
                    $duplicateInvoiceNumber = (int) ($exception->errorInfo[1] ?? 0) === 1062
                        && strpos((string) ($exception->errorInfo[2] ?? ''), 'invoice_no') !== false;
                    if (!$duplicateInvoiceNumber || $attempt === 4) {
                        throw $exception;
                    }
                }
            }
            $invoiceId = (int) $this->db->lastInsertId();

            $itemInsert = $this->db->prepare("
                INSERT INTO invoice_items (invoice_id, type, description, quantity, unit_price, amount)
                VALUES (:invoice_id, :type, :description, 1.00, :unit_price, :amount)
            ");
            foreach ($items as $item) {
                $itemInsert->execute([
                    'invoice_id' => $invoiceId,
                    'type' => $item['type'],
                    'description' => $item['description'],
                    'unit_price' => self::formatCents($item['amount_cents']),
                    'amount' => self::formatCents($item['amount_cents']),
                ]);
            }

            $this->recordAudit(
                $actorId,
                'invoice_generated',
                $invoiceId,
                'Generated invoice ' . $invoiceNumber . ' for booking ' . $booking['reference']
            );
            if ($discountCents > 0) {
                $this->recordAudit(
                    $actorId,
                    'invoice_discount_approved',
                    $invoiceId,
                    'Manager-approved discount of ₱' . self::formatCents($discountCents)
                        . ' for invoice ' . $invoiceNumber . '. Reason: ' . $discountReason
                );
            }

            $this->db->commit();

            return $invoiceId;
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            if ($exception instanceof PDOException
                && (int) ($exception->errorInfo[1] ?? 0) === 1062
                && strpos((string) ($exception->errorInfo[2] ?? ''), 'booking_id') !== false
            ) {
                throw new DomainException('An invoice already exists for this booking.', 0, $exception);
            }

            throw $exception;
        }
    }

    private function netPaymentsCents(int $bookingId, bool $forUpdate = false): int
    {
        $sql = "
            SELECT type, amount
            FROM payments
            WHERE booking_id = :booking_id
            ORDER BY id
        ";
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }
        $statement = $this->db->prepare($sql);
        $statement->execute(['booking_id' => $bookingId]);

        $netPaidCents = 0;
        foreach ($statement->fetchAll() as $payment) {
            $amountCents = self::moneyToCents((string) $payment['amount']);
            $netPaidCents += $payment['type'] === 'refund'
                ? -$amountCents
                : $amountCents;
        }

        return $netPaidCents;
    }

    private function requireManager(int $userId): void
    {
        $statement = $this->db->prepare("
            SELECT r.name
            FROM users u
            INNER JOIN roles r ON r.id = u.role_id
            WHERE u.id = :user_id AND u.status = 'active'
        ");
        $statement->execute(['user_id' => $userId]);

        if ($statement->fetchColumn() !== 'manager') {
            throw new DomainException('Only an active manager can approve an invoice discount.');
        }
    }

    private function newInvoiceNumber(): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $invoiceNumber = 'INV-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
            $statement = $this->db->prepare("
                SELECT COUNT(*) FROM invoices WHERE invoice_no = :invoice_no
            ");
            $statement->execute(['invoice_no' => $invoiceNumber]);
            if ((int) $statement->fetchColumn() === 0) {
                return $invoiceNumber;
            }
        }

        throw new RuntimeException('Unable to generate a unique invoice number.');
    }

    private function recordAudit(int $userId, string $action, int $invoiceId, string $details): void
    {
        $statement = $this->db->prepare("
            INSERT INTO audit_logs (user_id, action, entity, entity_id, details)
            VALUES (:user_id, :action, 'invoice', :entity_id, :details)
        ");
        $statement->execute([
            'user_id' => $userId,
            'action' => $action,
            'entity_id' => $invoiceId,
            'details' => $details,
        ]);
    }

    private static function lineItem(string $type, string $description, int $amountCents): array
    {
        return [
            'type' => $type,
            'description' => $description,
            'amount_cents' => $amountCents,
        ];
    }

    private static function proratedCents(int $hourlyRateCents, int $durationSeconds): int
    {
        if ($hourlyRateCents < 0 || $durationSeconds < 0) {
            throw new InvalidArgumentException('Rates and durations cannot be negative.');
        }

        return intdiv(($hourlyRateCents * $durationSeconds) + 1800, 3600);
    }

    private static function durationLabel(int $durationSeconds): string
    {
        $hours = intdiv($durationSeconds, 3600);
        $minutes = intdiv($durationSeconds % 3600, 60);
        $seconds = $durationSeconds % 60;
        $parts = [];
        if ($hours > 0) {
            $parts[] = $hours . 'h';
        }
        if ($minutes > 0) {
            $parts[] = $minutes . 'm';
        }
        if ($seconds > 0 || !$parts) {
            $parts[] = $seconds . 's';
        }

        return implode(' ', $parts);
    }

    private static function setCurrentPaymentSummary(array &$invoice): void
    {
        $invoice['outstanding_cents'] = max(
            0,
            $invoice['total_cents'] - $invoice['net_paid_cents']
        );
        $invoice['credit_cents'] = max(
            0,
            $invoice['net_paid_cents'] - $invoice['total_cents']
        );
        $invoice['current_status'] = self::paymentStatus(
            $invoice['total_cents'],
            $invoice['net_paid_cents'],
            (string) $invoice['status']
        );
    }

    private static function paymentStatus(int $totalCents, int $netPaidCents, string $storedStatus = ''): string
    {
        if ($storedStatus === 'void') {
            return 'void';
        }
        if ($netPaidCents >= $totalCents) {
            return 'paid';
        }
        if ($netPaidCents > 0) {
            return 'partial';
        }

        return 'unpaid';
    }

    private static function inputMoneyToCents(string $value): int
    {
        $value = trim($value);
        if (!preg_match('/^(?:0|[1-9]\d{0,7})(?:\.\d{1,2})?$/', $value)) {
            throw new DomainException('Enter a non-negative amount with no more than two decimal places.');
        }

        return self::moneyToCents($value);
    }

    private static function moneyToCents(string $value): int
    {
        $value = trim($value);
        if (!preg_match('/^(?:0|[1-9]\d{0,13})(?:\.\d{1,2})?$/', $value)) {
            throw new DomainException('A database amount is outside the supported currency format.');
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
