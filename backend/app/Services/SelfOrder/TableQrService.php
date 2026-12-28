<?php

declare(strict_types=1);

namespace App\Services\SelfOrder;

use App\Exceptions\SelfOrderException;
use App\Models\DiningTable;
use App\Models\SelfOrderEvent;
use App\Models\TableQrToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Throwable;

final class TableQrService
{
    /** @return list<array<string, mixed>> */
    public function tables(int $outletId): array
    {
        $tables = DiningTable::query()
            ->where('outlet_id', $outletId)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $tokens = TableQrToken::query()
            ->where('outlet_id', $outletId)
            ->orderByDesc('id')
            ->get()
            ->unique('dining_table_id')
            ->keyBy('dining_table_id');

        return $tables->map(function (DiningTable $table) use ($tokens): array {
            /** @var TableQrToken|null $token */
            $token = $tokens->get($table->id);
            $status = $token === null ? 'none' : ($token->status === TableQrToken::STATUS_ACTIVE ? 'active' : 'revoked');

            return [
                'table_id' => (int) $table->id,
                'code' => $table->code,
                'name' => $table->name,
                'is_active' => (bool) $table->is_active,
                'qr_status' => $status,
                'issued_at' => $token?->created_at?->toIso8601String(),
                'revoked_at' => $token?->revoked_at?->toIso8601String(),
                'last_scanned_at' => $token?->last_scanned_at?->toIso8601String(),
            ];
        })->values()->all();
    }

    /** @return array{token: string, public_url: string, model: TableQrToken} */
    public function generate(int $outletId, int $tableId, User $actor): array
    {
        $baseUrl = $this->publicBaseUrl();
        $attempts = 0;

        do {
            $plain = bin2hex(random_bytes(32));
            $hash = hash('sha256', $plain);

            try {
                $model = $this->generateInTransaction($outletId, $tableId, $actor, $hash);
                break;
            } catch (Throwable $e) {
                $attempts++;
                if (! $this->isUniqueViolation($e) || $attempts >= 3) {
                    throw $e;
                }
            }
        } while (true);

        return [
            'token' => $plain,
            'public_url' => rtrim($baseUrl, '/').'/order/'.rawurlencode($plain),
            'model' => $model,
        ];
    }

    private function generateInTransaction(int $outletId, int $tableId, User $actor, string $hash): TableQrToken
    {
        return DB::transaction(function () use ($outletId, $tableId, $actor, $hash): TableQrToken {
            $table = DiningTable::query()
                ->where('outlet_id', $outletId)
                ->whereKey($tableId)
                ->lockForUpdate()
                ->first();

            if ($table === null || ! $table->is_active) {
                throw SelfOrderException::unprocessable('table_unavailable', 'Meja tidak ditemukan atau tidak aktif.');
            }

            $existing = TableQrToken::query()
                ->where('dining_table_id', $tableId)
                ->where('status', TableQrToken::STATUS_ACTIVE)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                $existing->update([
                    'status' => TableQrToken::STATUS_REVOKED,
                    'revoked_reason' => 'regenerated',
                    'revoked_by' => $actor->id,
                    'revoked_at' => now(),
                ]);
            }

            $token = TableQrToken::query()->create([
                'outlet_id' => $outletId,
                'dining_table_id' => $tableId,
                'token_hash' => $hash,
                'status' => TableQrToken::STATUS_ACTIVE,
                'created_by' => $actor->id,
            ]);

            $this->event($outletId, $tableId, $token->id, $existing === null ? 'qr_generated' : 'qr_regenerated', $actor);

            return $token;
        });
    }

    private function isUniqueViolation(Throwable $e): bool
    {
        $current = $e;
        while ($current !== null) {
            if (str_contains($current->getMessage(), '23505') || str_contains($current->getMessage(), 'duplicate key')) {
                return true;
            }
            $current = $current->getPrevious();
        }

        return false;
    }

    public function revoke(int $outletId, int $tableId, ?string $reason, User $actor): TableQrToken
    {
        return DB::transaction(function () use ($outletId, $tableId, $reason, $actor): TableQrToken {
            $table = DiningTable::query()
                ->where('outlet_id', $outletId)
                ->whereKey($tableId)
                ->lockForUpdate()
                ->first();

            if ($table === null) {
                throw SelfOrderException::unprocessable('table_unavailable', 'Meja tidak ditemukan.');
            }

            $token = TableQrToken::query()
                ->where('outlet_id', $outletId)
                ->where('dining_table_id', $tableId)
                ->where('status', TableQrToken::STATUS_ACTIVE)
                ->lockForUpdate()
                ->first();

            if ($token === null) {
                throw SelfOrderException::conflict('table_qr_not_found', 'Meja tidak memiliki QR aktif.');
            }

            $token->update([
                'status' => TableQrToken::STATUS_REVOKED,
                'revoked_reason' => $reason !== null && trim($reason) !== '' ? mb_substr(trim($reason), 0, 255) : 'revoked_by_staff',
                'revoked_by' => $actor->id,
                'revoked_at' => now(),
            ]);

            $this->event($outletId, $tableId, $token->id, 'qr_revoked', $actor, ['reason' => $token->revoked_reason]);

            return $token;
        });
    }

    public function findActiveByToken(string $plainToken): TableQrToken
    {
        $hash = hash('sha256', $plainToken);
        $token = TableQrToken::query()
            ->with(['diningTable', 'outlet'])
            ->where('token_hash', $hash)
            ->where('status', TableQrToken::STATUS_ACTIVE)
            ->first();

        if ($token === null || $token->diningTable === null || ! $token->diningTable->is_active
            || (int) $token->diningTable->outlet_id !== (int) $token->outlet_id) {
            throw SelfOrderException::tableNotFound();
        }

        $lastScan = $token->last_scanned_at;
        if ($lastScan === null || $lastScan->diffInSeconds(now(), true) >= (int) config('self_order.scan_throttle_seconds', 60)) {
            TableQrToken::query()->whereKey($token->id)->update([
                'last_scanned_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $token;
    }

    public function publicBaseUrl(): string
    {
        $base = trim((string) config('self_order.public_base_url', ''));

        if ($base === '') {
            throw SelfOrderException::unprocessable('self_order_public_url_missing', 'SELF_ORDER_PUBLIC_BASE_URL belum dikonfigurasi.');
        }

        if (app()->isProduction() && ! str_starts_with(strtolower($base), 'https://')) {
            throw SelfOrderException::unprocessable('self_order_public_url_insecure', 'SELF_ORDER_PUBLIC_BASE_URL wajib HTTPS di produksi.');
        }

        return $base;
    }

    /** @param array<string, mixed> $payload */
    private function event(int $outletId, int $tableId, ?int $tokenId, string $type, ?User $actor, array $payload = []): void
    {
        SelfOrderEvent::query()->create([
            'outlet_id' => $outletId,
            'dining_table_id' => $tableId,
            'table_qr_token_id' => $tokenId,
            'self_order_request_id' => null,
            'event_type' => $type,
            'actor_id' => $actor?->id,
            'payload' => $payload,
            'created_at' => now(),
        ]);
    }
}
