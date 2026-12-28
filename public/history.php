<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../src/Support/View.php';
require_once __DIR__ . '/../src/Support/Auth.php';
require_once __DIR__ . '/../src/Support/BookingHistoryFilters.php';
require_once __DIR__ . '/../src/Support/BookingHistoryView.php';
require_once __DIR__ . '/../src/Models/BookingHistoryRepository.php';

Auth::requireCustomer(databaseConnection());
$db = databaseConnection();
$filters = BookingHistoryFilters::fromQuery($_GET);
$repository = new BookingHistoryRepository($db);
$userId = (int) $_SESSION['user']['id'];
$result = $repository->searchForCustomer($userId, $filters);
$detailRequested = array_key_exists('id', $_GET);
$bookingId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
$detail = $bookingId !== false && $bookingId !== null && $bookingId > 0
    ? $repository->detailForCustomer($bookingId, $userId)
    : null;
$body = BookingHistoryView::content(
    'My booking and transaction history',
    'history.php',
    $filters,
    $result,
    $detail,
    false,
    $detailRequested
);

View::layout('My booking history', $body);
