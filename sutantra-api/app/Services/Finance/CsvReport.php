<?php

namespace App\Services\Finance;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Small dependency-free CSV writer for Excel-compatible report downloads.
 *
 * Uses a UTF-8 BOM so Excel reads Indian rupee text correctly, CRLF line
 * endings for Windows Excel, RFC-4180 quoting, and neutralises leading formula
 * characters so user-entered descriptions can never become spreadsheet
 * formulas when a report is opened.
 */
final class CsvReport
{
    /**
     * @param  array<int, string>  $headers
     * @param  array<int, array<int, mixed>>  $rows
     */
    public static function response(string $filename, array $headers, array $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($headers, $rows): void {
            $output = fopen('php://output', 'w');
            fwrite($output, "\xEF\xBB\xBF");
            fwrite($output, self::line($headers));

            foreach ($rows as $row) {
                fwrite($output, self::line($row));
            }

            fclose($output);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public static function filename(string $report, ?string $from, ?string $to): string
    {
        $suffix = $from !== null
            ? $from.($to !== null && $to !== $from ? '-to-'.$to : '')
            : 'all';

        return sprintf('SUTANTRA-%s-%s.csv', strtoupper(preg_replace('/[^a-z0-9]+/i', '-', $report)), $suffix);
    }

    /**
     * @param  array<int, mixed>  $fields
     */
    private static function line(array $fields): string
    {
        return implode(',', array_map(static function ($field): string {
            $value = (string) ($field ?? '');

            // Prevent CSV formula injection from user-authored ledger text.
            if ($value !== '' && preg_match('/^[=+\-@\t\r]/', $value)) {
                $value = "'".$value;
            }

            if (preg_match('/[",\r\n]/', $value)) {
                return '"'.str_replace('"', '""', $value).'"';
            }

            return $value;
        }, $fields))."\r\n";
    }
}
