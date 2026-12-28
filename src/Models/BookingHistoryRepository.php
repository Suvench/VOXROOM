<?php

declare(strict_types=1);

final class BookingHistoryRepository
{
    private const PAGE_SIZE = 25;

    public function __construct(private PDO $db)
    {
    }

    public function searchForCustomer(int $userId, array $filters): array
    {
        return $this->search($filters, $userId);
    }

    public function searchAll(array $filters): array
    {
        return $this->search($filters, null);
    }

    public function detailForCustomer(int $bookingId, int $userId): ?array
    {
        return $this->loadDetail(
            'b.id = :booking_id AND c.user_id = :user_id',
            ['booking_id' => $bookingId, 'user_id' => $userId]
        );
    }

    public function detail(int $bookingId): ?array
    {
        return $this->loadDetail('b.id = :booking_id', ['booking_id' => $bookingId]);
    }

    private function search(array $filters, ?int $customerUserId): array
    {
        $conditions = [];
        $parameters = [];
        if ($customerUserId !== null) {
            $conditions[] = 'c.user_id = :customer_user_id';
            $parameters['customer_user_id'] = $customerUserId;
        }

        if (($filters['from'] ?? '') !== '') {
            $conditions[] = 'b.start_at >= :date_from';
            $parameters['date_from'] = $filters['from'] . ' 00:00:00';
        }
        if (($filters['to'] ?? '') !== '') {
            $conditions[] = 'b.start_at < :date_to';
            $parameters['date_to'] = (new DateTimeImmutable($filters['to']))
                ->modify('+1 day')
                ->format('Y-m-d 00:00:00');
        }
        if (($filters['search'] ?? '') !== '') {
            $pattern = '%' . $filters['search'] . '%';
            $conditions[] = '(
                b.reference LIKE :reference_search
                OR c.full_name LIKE :customer_search
                OR c.email LIKE :email_search
                OR c.phone LIKE :phone_search
                OR r.name LIKE :room_search
                OR r.code LIKE :room_code_search
                OR b.source LIKE :source_search
                OR b.status LIKE :status_search
            )';
            $parameters += [
                'reference_search' => $pattern,
                'customer_search' => $pattern,
                'email_search' => $pattern,
                'phone_search' => $pattern,
                'room_search' => $pattern,
                'room_code_search' => $pattern,
                'source_search' => $pattern,
                'status_search' => $pattern,
            ];
        }

        $allowedStatuses = ['pending', 'confirmed', 'checked_in', 'completed', 'rejected', 'cancelled', 'no_show'];
        if (in_array($filters['status'] ?? '', $allowedStatuses, true)) {
            $conditions[] = 'b.status = :status_filter';
            $parameters['status_filter'] = $filters['status'];
        }

        $where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
        $fromSql = "
            FROM bookings b
            INNER JOIN customers c ON c.id = b.customer_id
            INNER JOIN rooms r ON r.id = b.room_id
        ";
        $countQuery = $this->db->prepare('SELECT COUNT(*) ' . $fromSql . $where);
        $countQuery->execute($parameters);
        $total = (int) $countQuery->fetchColumn();
        $pageSize = self::PAGE_SIZE;
        $totalPages = max(1, (int) ceil($total / $pageSize));
        $page = min(max(1, (int) ($filters['page'] ?? 1)), $totalPages);
        $offset = ($page - 1) * $pageSize;

        $bookingQuery = $this->db->prepare("
            SELECT b.id, b.reference, b.start_at, b.end_at, b.source, b.status,
                   c.full_name AS customer_name, r.name AS room_name, r.code AS room_code
            " . $fromSql . $where . "
            ORDER BY b.start_at DESC, b.id DESC
            LIMIT {$pageSize} OFFSET {$offset}
        ");
        $bookingQuery->execute($parameters);

        return [
            'rows' => $bookingQuery->fetchAll(),
            'total' => $total,
            'page' => $page,
            'page_size' => $pageSize,
            'total_pages' => $totalPages,
        ];
    }

    private function loadDetail(string $condition, array $parameters): ?array
    {
        $bookingQuery = $this->db->prepare("
            SELECT b.id, b.reference, b.start_at, b.end_at, b.source, b.status,
                   b.guest_count, b.quoted_rate, b.deposit_required, b.created_at, b.updated_at,
                   c.full_name AS customer_name, c.email AS customer_email, c.phone AS customer_phone,
                   r.name AS room_name, r.code AS room_code, rc.name AS category_name,
                   p.name AS package_name
            FROM bookings b
            INNER JOIN customers c ON c.id = b.customer_id
            INNER JOIN rooms r ON r.id = b.room_id
            INNER JOIN room_categories rc ON rc.id = r.category_id
            LEFT JOIN packages p ON p.id = b.package_id
            WHERE {$condition}
            LIMIT 1
        ");
        $bookingQuery->execute($parameters);
        $booking = $bookingQuery->fetch();
        if (!$booking) {
            return null;
        }

        $bookingId = (int) $booking['id'];
        $statusHistoryQuery = $this->db->prepare("
            SELECT h.status, h.reason, h.created_at, u.full_name AS changed_by_name
            FROM booking_status_history h
            LEFT JOIN users u ON u.id = h.changed_by
            WHERE h.booking_id = :booking_id
            ORDER BY h.created_at, h.id
        ");
        $statusHistoryQuery->execute(['booking_id' => $bookingId]);
        $booking['status_history'] = $statusHistoryQuery->fetchAll();

        $changeRequestsQuery = $this->db->prepare("
            SELECT cr.details, cr.status, cr.created_at, cr.updated_at,
                   u.full_name AS handled_by_name
            FROM booking_change_requests cr
            LEFT JOIN users u ON u.id = cr.handled_by
            WHERE cr.booking_id = :booking_id
            ORDER BY cr.created_at, cr.id
        ");
        $changeRequestsQuery->execute(['booking_id' => $bookingId]);
        $booking['change_requests'] = $changeRequestsQuery->fetchAll();

        $invoiceQuery = $this->db->prepare("
            SELECT id, invoice_no, subtotal, discount, tax, total, status, created_at
            FROM invoices
            WHERE booking_id = :booking_id
            ORDER BY created_at, id
        ");
        $invoiceQuery->execute(['booking_id' => $bookingId]);
        $booking['invoices'] = $invoiceQuery->fetchAll();
        $invoiceItemsQuery = $this->db->prepare("
            SELECT type, description, quantity, unit_price, amount
            FROM invoice_items
            WHERE invoice_id = :invoice_id
            ORDER BY id
        ");
        foreach ($booking['invoices'] as &$invoice) {
            $invoiceItemsQuery->execute(['invoice_id' => (int) $invoice['id']]);
            $invoice['items'] = $invoiceItemsQuery->fetchAll();
        }
        unset($invoice);

        $paymentsQuery = $this->db->prepare("
            SELECT p.receipt_no, p.type, p.method, p.amount, p.external_ref, p.created_at,
                   u.full_name AS received_by_name
            FROM payments p
            INNER JOIN users u ON u.id = p.received_by
            WHERE p.booking_id = :booking_id
            ORDER BY p.created_at, p.id
        ");
        $paymentsQuery->execute(['booking_id' => $bookingId]);
        $booking['payments'] = $paymentsQuery->fetchAll();

        return $booking;
    }
}
