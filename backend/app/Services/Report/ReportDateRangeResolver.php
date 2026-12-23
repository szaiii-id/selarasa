<?php

declare(strict_types=1);

namespace App\Services\Report;

use App\DTOs\Report\ReportDateRange;
use App\Models\Outlet;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Single source of truth for report periods (PRD-SR-REP-001 FR-REP-01).
 *
 * Local calendar days are resolved in the outlet timezone and converted to a
 * half-open UTC interval so the B-Tree indexes on the timestamp columns stay
 * usable (no DATE(col AT TIME ZONE ...) wrapping).
 */
final class ReportDateRangeResolver
{
    public const MAX_DAYS = 92;

    public const PRESETS = ['today', '7d', '30d', 'this_month', 'custom'];

    /**
     * @param  array<string, mixed>  $filters
     */
    public function resolve(array $filters, Outlet $outlet): ReportDateRange
    {
        $timezone = $outlet->timezone;
        $preset = (string) ($filters['preset'] ?? 'today');

        if (! in_array($preset, self::PRESETS, true)) {
            throw ValidationException::withMessages(['preset' => ['The selected preset is invalid.']]);
        }

        $today = CarbonImmutable::now($timezone)->startOfDay();

        [$from, $to] = match ($preset) {
            'today' => [$today, $today],
            '7d' => [$today->subDays(6), $today],
            '30d' => [$today->subDays(29), $today],
            'this_month' => [$today->startOfMonth(), $today],
            'custom' => $this->customBounds($filters, $timezone),
        };

        if ($from->greaterThan($to)) {
            throw ValidationException::withMessages(['date_from' => ['The start date must be before the end date.']]);
        }

        $days = (int) $from->diffInDays($to) + 1;

        if ($days > self::MAX_DAYS) {
            throw ValidationException::withMessages([
                'date_to' => ['The report range may not be longer than '.self::MAX_DAYS.' days.'],
            ]);
        }

        $previousTo = $from->subDay();
        $previousFrom = $previousTo->subDays($days - 1);

        return new ReportDateRange(
            preset: $preset,
            timezone: $timezone,
            startUtc: $from->utc(),
            endUtc: $to->addDay()->startOfDay()->utc(),
            previousStartUtc: $previousFrom->utc(),
            previousEndUtc: $previousTo->addDay()->startOfDay()->utc(),
            dateFrom: $from->format('Y-m-d'),
            dateTo: $to->format('Y-m-d'),
            previousDateFrom: $previousFrom->format('Y-m-d'),
            previousDateTo: $previousTo->format('Y-m-d'),
            granularity: $days === 1 ? 'hour' : 'day',
            days: $days,
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function customBounds(array $filters, string $timezone): array
    {
        if (empty($filters['date_from']) || empty($filters['date_to'])) {
            throw ValidationException::withMessages([
                'date_from' => ['Both date_from and date_to are required for a custom range.'],
            ]);
        }

        return [
            CarbonImmutable::parse((string) $filters['date_from'], $timezone)->startOfDay(),
            CarbonImmutable::parse((string) $filters['date_to'], $timezone)->startOfDay(),
        ];
    }
}
