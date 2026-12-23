<?php

declare(strict_types=1);

namespace App\DTOs\Shift;

use App\Models\CashierShift;

/**
 * Live X-Report payload: point-in-time summary and handover segments.
 */
final readonly class XReportResult
{
    /**
     * @param  list<array<string, mixed>>  $handoverSegments
     */
    public function __construct(
        public CashierShift $shift,
        public ShiftReconciliationSummary $summary,
        public array $handoverSegments,
        public string $generatedAt,
    ) {}
}
