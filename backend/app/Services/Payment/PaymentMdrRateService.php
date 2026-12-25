<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Exceptions\PaymentGatewayValidationException;
use App\Models\Outlet;
use App\Models\PaymentGlobalLock;
use App\Models\PaymentMdrRate;
use App\Models\User;
use App\Support\BcMath;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Versioned append-only MDR rate management (PRD-SR-PAY-003 §4.1, §8.1).
 *
 * Writes serialize on the outlet row for outlet-specific tiers or on
 * payment_global_locks('mdr_rates_global') for global tiers.
 */
final class PaymentMdrRateService
{
    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginateForOutlet(int $outletId, array $filters = [], int $perPage = 50): LengthAwarePaginator
    {
        return PaymentMdrRate::query()
            ->where(function ($query) use ($outletId): void {
                $query->whereNull('outlet_id')->orWhere('outlet_id', $outletId);
            })
            ->when(isset($filters['provider']) && $filters['provider'] !== '', fn ($query) => $query->where('provider', (string) $filters['provider']))
            ->when(isset($filters['outlet_scope']) && $filters['outlet_scope'] === 'global', fn ($query) => $query->whereNull('outlet_id'))
            ->when(isset($filters['outlet_scope']) && $filters['outlet_scope'] === 'outlet', fn ($query) => $query->where('outlet_id', $outletId))
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->paginate(min(max($perPage, 1), 100));
    }

    public function findForOutlet(int $id, int $outletId): PaymentMdrRate
    {
        $rate = PaymentMdrRate::query()->whereKey($id)->first();

        if (! $rate instanceof PaymentMdrRate
            || ($rate->outlet_id !== null && (int) $rate->outlet_id !== $outletId)) {
            throw (new ModelNotFoundException)->setModel(PaymentMdrRate::class, [$id]);
        }

        return $rate;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, int $outletId, User $actor): PaymentMdrRate
    {
        $scopeOutletId = array_key_exists('outlet_id', $data)
            ? ($data['outlet_id'] === null ? null : (int) $data['outlet_id'])
            : $outletId;

        if ($scopeOutletId !== null && $scopeOutletId !== $outletId) {
            throw ValidationException::withMessages([
                'outlet_id' => ['The rate must belong to the active outlet or be global.'],
            ]);
        }

        $effectiveFrom = CarbonImmutable::parse((string) $data['effective_from']);
        $effectiveTo = isset($data['effective_to']) && $data['effective_to'] !== ''
            ? CarbonImmutable::parse((string) $data['effective_to'])
            : null;

        if ($effectiveTo !== null && $effectiveTo->lessThanOrEqualTo($effectiveFrom)) {
            throw ValidationException::withMessages([
                'effective_to' => ['The effective_to must be after effective_from.'],
            ]);
        }

        $min = BcMath::round((string) $data['min_amount'], BcMath::MONEY_SCALE);
        $max = isset($data['max_amount']) && $data['max_amount'] !== ''
            ? BcMath::round((string) $data['max_amount'], BcMath::MONEY_SCALE)
            : null;

        if ($max !== null && bccomp($max, $min, BcMath::MONEY_SCALE) < 0) {
            throw ValidationException::withMessages([
                'max_amount' => ['The max_amount must be greater than or equal to min_amount.'],
            ]);
        }

        return DB::transaction(function () use ($data, $scopeOutletId, $effectiveFrom, $effectiveTo, $min, $max, $actor): PaymentMdrRate {
            if ($scopeOutletId !== null) {
                Outlet::query()->whereKey($scopeOutletId)->lockForUpdate()->firstOrFail();
            } else {
                PaymentGlobalLock::query()
                    ->whereKey(PaymentGlobalLock::SCOPE_MDR_RATES_GLOBAL)
                    ->lockForUpdate()
                    ->firstOrFail();
            }

            try {
                return PaymentMdrRate::query()->create([
                    'outlet_id' => $scopeOutletId,
                    'provider' => (string) $data['provider'],
                    'payment_method' => (string) ($data['payment_method'] ?? PaymentMdrRate::METHOD_QRIS),
                    'min_amount' => $min,
                    'max_amount' => $max,
                    'percent_rate' => BcMath::round((string) $data['percent_rate'], 4),
                    'fixed_fee' => BcMath::round((string) $data['fixed_fee'], BcMath::MONEY_SCALE),
                    'fee_bearer' => (string) ($data['fee_bearer'] ?? PaymentMdrRate::FEE_BEARER_MERCHANT),
                    'effective_from' => $effectiveFrom,
                    'effective_to' => $effectiveTo,
                    'created_by_user_id' => $actor->id,
                    'notes' => isset($data['notes']) ? trim((string) $data['notes']) : null,
                ]);
            } catch (QueryException $exception) {
                $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());

                if ($sqlState === '23P01' || str_contains(strtolower($exception->getMessage()), 'overlap')) {
                    throw PaymentGatewayValidationException::mdrRateOverlap();
                }

                throw $exception;
            }
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(PaymentMdrRate $rate, array $data, int $outletId): PaymentMdrRate
    {
        $onlyEffectiveTo = array_keys($data) === ['effective_to'];

        if (! $onlyEffectiveTo) {
            throw ValidationException::withMessages([
                'effective_to' => ['MDR rates are append-only; only effective_to may be set once to close a rate.'],
            ]);
        }

        return $this->close($rate, (string) $data['effective_to'], $outletId);
    }

    public function close(PaymentMdrRate $rate, string $effectiveTo, int $outletId): PaymentMdrRate
    {
        if ($rate->outlet_id !== null && (int) $rate->outlet_id !== $outletId) {
            throw (new ModelNotFoundException)->setModel(PaymentMdrRate::class, [$rate->id]);
        }

        $to = CarbonImmutable::parse($effectiveTo);

        if ($to->lessThanOrEqualTo($rate->effective_from)) {
            throw ValidationException::withMessages([
                'effective_to' => ['The effective_to must be after effective_from.'],
            ]);
        }

        if ($rate->effective_to !== null) {
            throw ValidationException::withMessages([
                'effective_to' => ['The MDR rate effective period is already closed.'],
            ]);
        }

        return DB::transaction(function () use ($rate, $to, $outletId): PaymentMdrRate {
            if ($rate->outlet_id !== null) {
                Outlet::query()->whereKey($outletId)->lockForUpdate()->firstOrFail();
            } else {
                PaymentGlobalLock::query()
                    ->whereKey(PaymentGlobalLock::SCOPE_MDR_RATES_GLOBAL)
                    ->lockForUpdate()
                    ->firstOrFail();
            }

            $locked = PaymentMdrRate::query()->whereKey($rate->id)->lockForUpdate()->firstOrFail();

            if ($locked->effective_to !== null) {
                throw ValidationException::withMessages([
                    'effective_to' => ['The MDR rate effective period is already closed.'],
                ]);
            }

            try {
                DB::table('payment_mdr_rates')->where('id', $locked->id)->update([
                    'effective_to' => $to,
                    'updated_at' => now(),
                ]);
            } catch (QueryException $exception) {
                $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());

                if ($sqlState === '23P01' || str_contains(strtolower($exception->getMessage()), 'overlap')) {
                    throw PaymentGatewayValidationException::mdrRateOverlap();
                }

                throw $exception;
            }

            return $locked->fresh();
        });
    }
}
