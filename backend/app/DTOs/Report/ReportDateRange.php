<?php

declare(strict_types=1);

namespace App\DTOs\Report;

use Carbon\CarbonImmutable;

/**
 * Resolved report period.
 *
 * `startUtc`/`endUtc` are the half-open UTC bounds used against the indexed
 * timestamp columns; the date strings are the outlet-local calendar days.
 */
final readonly class ReportDateRange
{
    public function __construct(
        public string $preset,
        public string $timezone,
        public CarbonImmutable $startUtc,
        public CarbonImmutable $endUtc,
        public CarbonImmutable $previousStartUtc,
        public CarbonImmutable $previousEndUtc,
        public string $dateFrom,
        public string $dateTo,
        public string $previousDateFrom,
        public string $previousDateTo,
        public string $granularity,
        public int $days,
    ) {}

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return [
            'preset' => $this->preset,
            'timezone' => $this->timezone,
            'date_from' => $this->dateFrom,
            'date_to' => $this->dateTo,
            'previous_date_from' => $this->previousDateFrom,
            'previous_date_to' => $this->previousDateTo,
            'granularity' => $this->granularity,
        ];
    }
}
