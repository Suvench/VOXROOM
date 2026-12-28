<?php

declare(strict_types=1);

final class SystemSettingsRepository
{
    private const DEFINITIONS = [
        'turnover_minutes' => [
            'label' => 'Room turnover (minutes)',
            'default' => '0',
            'minimum' => 0,
            'maximum' => 10080,
            'type' => 'integer',
        ],
        'default_deposit_amount' => [
            'label' => 'Default required deposit amount',
            'default' => '0.00',
            'minimum' => 0,
            'maximum' => 99999999.99,
            'type' => 'amount',
        ],
        'cancellation_cutoff_minutes' => [
            'label' => 'Cancellation cutoff (minutes)',
            'default' => '0',
            'minimum' => 0,
            'maximum' => 10080,
            'type' => 'integer',
        ],
        'reschedule_cutoff_minutes' => [
            'label' => 'Rescheduling cutoff (minutes)',
            'default' => '0',
            'minimum' => 0,
            'maximum' => 10080,
            'type' => 'integer',
        ],
        'max_booking_duration_minutes' => [
            'label' => 'Maximum booking duration (minutes)',
            'default' => '480',
            'minimum' => 60,
            'maximum' => 1440,
            'type' => 'integer',
        ],
    ];

    public function __construct(private PDO $db)
    {
    }

    public static function definitions(): array
    {
        return self::DEFINITIONS;
    }

    public function all(): array
    {
        $stored = $this->db->query('SELECT name,value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
        $values = [];
        foreach (self::DEFINITIONS as $name => $definition) {
            $values[$name] = array_key_exists($name, $stored)
                ? (string) $stored[$name]
                : $definition['default'];
        }

        return $values;
    }

    public function validate(array $input): array
    {
        $validated = [];
        $errors = [];
        foreach (self::DEFINITIONS as $name => $definition) {
            $raw = $input[$name] ?? null;
            if (!is_string($raw) && !is_int($raw) && !is_float($raw)) {
                $errors[] = $definition['label'] . ' is required and must be numeric.';
                continue;
            }

            $value = trim((string) $raw);
            if ($definition['type'] === 'amount') {
                if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $value)) {
                    $errors[] = 'Deposit amount must be between 0.00 and 99999999.99 with up to two decimals.';
                    continue;
                }
                $validated[$name] = number_format((float) $value, 2, '.', '');
                continue;
            }

            $number = filter_var($value, FILTER_VALIDATE_INT);
            if (
                $number === false
                || $number < $definition['minimum']
                || $number > $definition['maximum']
            ) {
                $errors[] = $definition['label']
                    . ' must be between '
                    . $definition['minimum']
                    . ' and '
                    . $definition['maximum']
                    . '.';
                continue;
            }

            $validated[$name] = (string) $number;
        }

        return [$validated, $errors];
    }

    public function save(array $values, int $userId): array
    {
        [$validated, $errors] = $this->validate($values);
        if ($errors !== [] || count($validated) !== count(self::DEFINITIONS)) {
            throw new InvalidArgumentException('Only a complete set of valid system settings can be saved.');
        }

        $this->db->beginTransaction();
        try {
            $stored = $this->db->query('SELECT name,value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
            $changes = [];
            $upsert = $this->db->prepare("
                INSERT INTO settings (name,value) VALUES (:name,:value)
                ON DUPLICATE KEY UPDATE value=VALUES(value)
            ");
            foreach ($validated as $name => $value) {
                $oldValue = array_key_exists($name, $stored) ? (string) $stored[$name] : null;
                if ($oldValue === $value) {
                    continue;
                }

                $upsert->execute(['name' => $name, 'value' => $value]);
                $changes[$name] = ['old' => $oldValue, 'new' => $value];
            }

            if ($changes !== []) {
                ManagerAccess::recordAudit(
                    $this->db,
                    $userId,
                    'system_settings_updated',
                    'settings',
                    null,
                    json_encode($changes, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                );
            }
            $this->db->commit();

            return $changes;
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }
}
