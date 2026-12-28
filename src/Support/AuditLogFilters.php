<?php

declare(strict_types=1);

final class AuditLogFilters
{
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

        $requestedPage = filter_var($query['page'] ?? 1, FILTER_VALIDATE_INT);

        return [
            'user' => mb_substr(self::scalar($query['user'] ?? ''), 0, 100),
            'action' => mb_substr(self::scalar($query['action'] ?? ''), 0, 60),
            'entity' => mb_substr(self::scalar($query['entity'] ?? ''), 0, 40),
            'from' => $from?->format('Y-m-d') ?? '',
            'to' => $to?->format('Y-m-d') ?? '',
            'from_value' => $fromValue,
            'to_value' => $toValue,
            'search' => mb_substr(self::scalar($query['q'] ?? ''), 0, 150),
            'page' => $requestedPage !== false && $requestedPage > 0 ? $requestedPage : 1,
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
