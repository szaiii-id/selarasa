<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\OfflineSyncIssue;
use App\Models\PosDevice;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;

/**
 * Read model of the Back Office offline sync review queue and device list
 * (PRD-SR-OFF-001).
 */
final class OfflineSyncReviewService
{
    /**
     * @return Collection<int, PosDevice>
     */
    public function devices(int $outletId): Collection
    {
        return PosDevice::query()
            ->where('outlet_id', $outletId)
            ->orderBy('device_code')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function issues(int $outletId, array $filters, int $perPage): LengthAwarePaginator
    {
        return OfflineSyncIssue::query()
            ->where('outlet_id', $outletId)
            ->with(['order', 'device'])
            ->when(
                isset($filters['status']) && $filters['status'] !== '',
                fn ($query) => $query->where('status', $filters['status']),
            )
            ->when(
                isset($filters['severity']) && $filters['severity'] !== '',
                fn ($query) => $query->where('severity', $filters['severity']),
            )
            ->when(
                isset($filters['issue_type']) && $filters['issue_type'] !== '',
                fn ($query) => $query->where('issue_type', $filters['issue_type']),
            )
            ->when(
                isset($filters['date_from']) && $filters['date_from'] !== '',
                fn ($query) => $query->whereDate('created_at', '>=', (string) $filters['date_from']),
            )
            ->when(
                isset($filters['date_to']) && $filters['date_to'] !== '',
                fn ($query) => $query->whereDate('created_at', '<=', (string) $filters['date_to']),
            )
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    public function openNeedsReviewCount(int $outletId): int
    {
        return OfflineSyncIssue::query()
            ->where('outlet_id', $outletId)
            ->where('severity', OfflineSyncIssue::SEVERITY_NEEDS_REVIEW)
            ->where('status', OfflineSyncIssue::STATUS_OPEN)
            ->count();
    }
}
