<?php

declare(strict_types=1);

final class ReportCsv
{
    public function render(array $report): string
    {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('Unable to prepare CSV output.');
        }

        try {
            fputcsv($stream, array_column($report['columns'], 'label'), ',', '"', '');
            foreach ($report['rows'] as $row) {
                $csvRow = [];
                foreach ($report['columns'] as $column) {
                    $value = $row[$column['key']] ?? '';
                    if (
                        $column['type'] === 'text'
                        && is_string($value)
                        && preg_match('/^[\s=+\-@]/', $value)
                    ) {
                        $value = "'" . $value;
                    }
                    $csvRow[] = $value;
                }
                fputcsv($stream, $csvRow, ',', '"', '');
            }

            rewind($stream);
            $content = stream_get_contents($stream);
            if ($content === false) {
                throw new RuntimeException('Unable to read prepared CSV output.');
            }

            return $content;
        } finally {
            fclose($stream);
        }
    }
}
