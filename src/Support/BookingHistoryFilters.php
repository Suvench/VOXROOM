<?php

declare(strict_types=1);

final class BookingHistoryFilters
{
    private const STATUSES = ['pending', 'confirmed', 'checked_in', 'completed', 'rejected', 'cancelled', 'no_show'];

    public static function fromQuery(array $query): array
    {
        $errors = [];
        $fromValue = self::scalar($query['from'] ?? '');
        $toValue = self::scalar($query['to'] ?? '');
        $from = self::parseDate($fromValue);
        $to = self::parseDate($toValue);
        if ($fromValue !== '' && $from === null) {
            $errors[] = 'Enter a valid start date.';
        }
        if ($toValue !== '' && $to === null) {
            $errors[] = 'Enter a valid end date.';
        }
        if ($from !== null && $to !== null && $from > $to) {
            $errors[] = 'The start date must be on or before the end date.';
            $from = null;
            $to = null;
        }

        $rawPage = filter_var($query['page'] ?? 1, FILTER_VALIDATE_INT);
        $page = $rawPage !== false && $rawPage > 0 ? $rawPage : 1;
        $status = self::scalar($query['status'] ?? '');
        if (!in_array($status, self::STATUSES, true)) {
            $status = '';
        }

        return [
            'from' => $from?->format('Y-m-d') ?? '',
            'to' => $to?->format('Y-m-d') ?? '',
            'from_value' => $fromValue,
            'to_value' => $toValue,
            'search' => mb_substr(self::scalar($query['q'] ?? ''), 0, 100),
            'status' => $status,
            'page' => $page,
            'errors' => $errors,
        ];
    }

    private static function parseDate(string $value): ?DateTimeImmutable
    {
        if ($value === '') {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $issues = DateTimeImmutable::getLastErrors();
        if (
            !$date
            || ($issues !== false && ($issues['warning_count'] > 0 || $issues['error_count'] > 0))
            || $date->format('Y-m-d') !== $value
        ) {
            return null;
        }

        return $date;
    }

    private static function scalar(mixed $value): string
    {
        return is_string($value) || is_numeric($value) ? trim((string) $value) : '';
    }
}
