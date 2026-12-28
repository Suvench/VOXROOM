<?php

declare(strict_types=1);

$managerPermission = 'manager.bookings.view';
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../src/Support/BookingHistoryFilters.php';
require_once __DIR__ . '/../../src/Support/BookingHistoryView.php';
require_once __DIR__ . '/../../src/Models/BookingHistoryRepository.php';

$filters = BookingHistoryFilters::fromQuery($_GET);
$repository = new BookingHistoryRepository($db);
$result = $repository->searchAll($filters);
$detailRequested = array_key_exists('id', $_GET);
$bookingId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
$detail = $bookingId !== false && $bookingId !== null && $bookingId > 0
    ? $repository->detail($bookingId)
    : null;
$body = BookingHistoryView::content(
    'System booking and transaction history',
    'history.php',
    $filters,
    $result,
    $detail,
    true,
    $detailRequested
);
$pageTitle = 'Booking history';
require __DIR__ . '/_render.php';
