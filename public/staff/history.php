<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../src/Support/View.php';
require_once __DIR__ . '/../../src/Support/Auth.php';
require_once __DIR__ . '/../../src/Support/BookingHistoryFilters.php';
require_once __DIR__ . '/../../src/Support/BookingHistoryView.php';
require_once __DIR__ . '/../../src/Models/BookingHistoryRepository.php';

$db = databaseConnection();
Auth::requireStaff($db);
if (($_SESSION['user']['role_name'] ?? '') !== 'staff') {
    http_response_code(403);
    echo 'Use the manager booking history page to access system-wide records.';
    exit;
}

$filters = BookingHistoryFilters::fromQuery($_GET);
$repository = new BookingHistoryRepository($db);
$result = $repository->searchAll($filters);
$detailRequested = array_key_exists('id', $_GET);
$bookingId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
$detail = $bookingId !== false && $bookingId !== null && $bookingId > 0
    ? $repository->detail($bookingId)
    : null;
$body = BookingHistoryView::content(
    'Booking and transaction history',
    'history.php',
    $filters,
    $result,
    $detail,
    false,
    $detailRequested
);

View::layout('Booking history', $body);
