<?php

declare(strict_types=1);

namespace App\Services\Report;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Safe CSV streaming (PRD-SR-REP-001 DL-REP-05).
 *
 * Formula injection is neutralised per free-text column only: a numeric
 * column such as `variance` may legitimately start with a minus sign.
 */
final class CsvExportService
{
    /**
     * @param  list<string>  $headers
     * @param  iterable<array<int|string, mixed>>  $rows
     * @param  list<string>  $textColumns  header names whose values are free text
     */
    public function streamDownload(string $filename, array $headers, iterable $rows, array $textColumns = []): StreamedResponse
    {
        return response()->streamDownload(function () use ($headers, $rows, $textColumns): void {
            $handle = fopen('php://output', 'w');

            if ($handle === false) {
                return;
            }

            // UTF-8 BOM keeps Excel happy with Indonesian characters.
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, $headers);

            foreach ($rows as $row) {
                $line = [];

                foreach ($headers as $header) {
                    $line[] = $this->escapeCell($row[$header] ?? '', in_array($header, $textColumns, true));
                }

                fputcsv($handle, $line);
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Neutralise a cell that a spreadsheet would execute as a formula.
     */
    public function escapeCell(mixed $value, bool $isTextColumn): string
    {
        $value = (string) ($value ?? '');

        if (! $isTextColumn) {
            return $value;
        }

        return preg_match('/^[\s]*[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }
}
