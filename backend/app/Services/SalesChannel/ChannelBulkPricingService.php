<?php

declare(strict_types=1);

namespace App\Services\SalesChannel;

use App\Exceptions\IdempotencyConflictException;
use App\Models\ChannelPriceBulkLog;
use App\Models\OutletModifierChannelPrice;
use App\Models\OutletModifierOption;
use App\Models\OutletProductVariant;
use App\Models\OutletVariantChannelPrice;
use App\Models\SalesChannel;
use App\Models\User;
use App\Support\BcMath;
use App\Support\OutletContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Bulk copy and markup of one channel's prices from a source channel (or the
 * outlet base price), with a dry-run simulation and an append-only audit log.
 *
 * Execution is idempotent: the Idempotency-Key is claimed by inserting the
 * audit row inside the same transaction that applies the prices. A replay
 * returns the stored summary, a reused key with another payload is a 409, and
 * the unique index resolves concurrent retries.
 */
final class ChannelBulkPricingService
{
    public const SCOPE_VARIANTS = 'variants';

    public const SCOPE_MODIFIER_OPTIONS = 'modifier_options';

    public const SCOPE_ALL = 'all';

    public const SCOPES = [self::SCOPE_VARIANTS, self::SCOPE_MODIFIER_OPTIONS, self::SCOPE_ALL];

    public const SOURCE_BASE = 'base';

    public function __construct(
        private readonly OutletContext $outletContext,
        private readonly ChannelBulkPricingCalculator $calculator,
    ) {}

    /**
     * Dry run: the same computation as execute(), with no writes.
     *
     * @param  array<string, mixed>  $payload
     * @return array{summary: array<string, array<string, int>>, items: list<array<string, mixed>>}
     */
    public function simulate(SalesChannel $target, array $payload): array
    {
        $plan = $this->plan($target, $payload, lock: false);

        return ['summary' => $plan['summary'], 'items' => $plan['items']];
    }

    /**
     * Apply the plan and record exactly one audit row.
     *
     * @param  array<string, mixed>  $payload
     * @return array{summary: array<string, array<string, int>>, items: list<array<string, mixed>>}
     */
    public function execute(SalesChannel $target, array $payload, User $user, string $idempotencyKey): array
    {
        $fingerprint = $this->fingerprint($target, $payload, $user);

        // Fast replay path outside the transaction.
        $existing = ChannelPriceBulkLog::query()->where('idempotency_key', $idempotencyKey)->first();

        if ($existing !== null) {
            return $this->replay($existing, $fingerprint);
        }

        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                return DB::transaction(function () use ($target, $payload, $user, $idempotencyKey, $fingerprint): array {
                    // Total lock order: channel row, then price rows by id.
                    SalesChannel::query()->whereKey($target->id)->lockForUpdate()->first()
                        ?? throw new ModelNotFoundException("Sales channel with ID {$target->id} not found.");

                    $plan = $this->plan($target, $payload, lock: true);

                    ChannelPriceBulkLog::query()->create([
                        'outlet_id' => $this->outletContext->id(),
                        'source_ref' => (string) $payload['source_ref'],
                        'target_sales_channel_id' => $target->id,
                        'idempotency_key' => $idempotencyKey,
                        'request_fingerprint' => $fingerprint,
                        'parameters_json' => $this->canonicalParameters($target, $payload),
                        'summary_json' => ['summary' => $plan['summary'], 'items' => $plan['items']],
                        'reason' => (string) $payload['reason'],
                        'executed_by' => $user->id,
                    ]);

                    $this->apply($plan['writes'], $user);

                    return ['summary' => $plan['summary'], 'items' => $plan['items']];
                });
            } catch (QueryException $exception) {
                if ((string) ($exception->errorInfo[0] ?? '') !== '23505') {
                    throw $exception;
                }

                // A concurrent retry may have claimed the key between our
                // lookup and insert; the unique index catches it.
                $existing = ChannelPriceBulkLog::query()->where('idempotency_key', $idempotencyKey)->first();

                if ($existing !== null) {
                    return $this->replay($existing, $fingerprint);
                }

                // Otherwise a concurrent writer created a price row we planned
                // to insert. The transaction rolled back, so retry once with
                // fresh state.
            }
        }

        throw new ConflictHttpException('Channel prices changed concurrently. Reload and try again.');
    }

    /**
     * @return array{summary: array<string, array<string, int>>, items: list<array<string, mixed>>}
     */
    private function replay(ChannelPriceBulkLog $log, string $fingerprint): array
    {
        if (! hash_equals((string) $log->request_fingerprint, $fingerprint)) {
            throw IdempotencyConflictException::keyReused();
        }

        /** @var array{summary: array<string, array<string, int>>, items: list<array<string, mixed>>} $stored */
        $stored = $log->summary_json;

        return $stored;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{
     *     summary: array<string, array<string, int>>,
     *     items: list<array<string, mixed>>,
     *     writes: list<array<string, mixed>>
     * }
     */
    private function plan(SalesChannel $target, array $payload, bool $lock): array
    {
        $outletId = $this->outletContext->id();
        $scope = (string) $payload['scope'];
        $source = $this->sourcePrices((string) $payload['source_ref'], $outletId, $target);

        $summary = [
            'variants' => ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0],
            'modifier_options' => ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0],
        ];
        $items = [];
        $writes = [];

        if ($scope !== self::SCOPE_MODIFIER_OPTIONS) {
            $this->planVariants($target, $outletId, $source['variants'], $payload, $lock, $summary, $items, $writes);
        }

        if ($scope !== self::SCOPE_VARIANTS) {
            $this->planModifierOptions($target, $outletId, $source['options'], $payload, $lock, $summary, $items, $writes);
        }

        return ['summary' => $summary, 'items' => $items, 'writes' => $writes];
    }

    /**
     * @param  array<int, array{price: string, available: bool, reason: ?string}>  $source
     * @param  array<string, mixed>  $payload
     * @param  array<string, array<string, int>>  $summary
     * @param  list<array<string, mixed>>  $items
     * @param  list<array<string, mixed>>  $writes
     */
    private function planVariants(
        SalesChannel $target,
        int $outletId,
        array $source,
        array $payload,
        bool $lock,
        array &$summary,
        array &$items,
        array &$writes,
    ): void {
        $targetRows = OutletVariantChannelPrice::query()
            ->where('outlet_id', $outletId)
            ->where('sales_channel_id', $target->id)
            ->whereIn('product_variant_id', array_keys($source))
            ->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get()
            ->keyBy('product_variant_id');

        $outletRows = OutletProductVariant::query()
            ->where('outlet_id', $outletId)
            ->whereHas('productVariant')
            ->get();

        foreach ($outletRows as $outletRow) {
            $variantId = (int) $outletRow->product_variant_id;
            $sourcePrice = $source[$variantId] ?? null;

            if ($sourcePrice === null) {
                $summary['variants']['skipped']++;
                $items[] = ['type' => 'variant', 'item_id' => $variantId, 'status' => 'skipped', 'reason' => 'no_source_price'];

                continue;
            }

            try {
                $price = $this->calculator->apply(
                    $sourcePrice['price'],
                    (string) $payload['markup_type'],
                    (string) $payload['markup_value'],
                    (string) ($payload['rounding_step'] ?? '0'),
                    (string) ($payload['rounding_mode'] ?? ChannelBulkPricingCalculator::ROUND_NEAREST),
                );
            } catch (InvalidArgumentException) {
                $summary['variants']['skipped']++;
                $items[] = ['type' => 'variant', 'item_id' => $variantId, 'status' => 'skipped', 'reason' => 'price_out_of_range'];

                continue;
            }

            $row = $targetRows->get($variantId);

            if ($row !== null && (string) $row->price === $price) {
                $summary['variants']['unchanged']++;
                $items[] = ['type' => 'variant', 'item_id' => $variantId, 'status' => 'unchanged', 'source_price' => $sourcePrice['price'], 'price' => $price];

                continue;
            }

            if ($row === null) {
                $summary['variants']['created']++;
                $items[] = ['type' => 'variant', 'item_id' => $variantId, 'status' => 'created', 'source_price' => $sourcePrice['price'], 'price' => $price];
                $writes[] = ['kind' => 'variant', 'row' => null, 'price' => $price, 'create' => [
                    'outlet_id' => $outletId,
                    'product_variant_id' => $variantId,
                    'sales_channel_id' => $target->id,
                    'price' => $price,
                    'is_available_on_channel' => $sourcePrice['available'],
                    'unavailable_reason' => $sourcePrice['reason'],
                    'version' => 1,
                ]];
            } else {
                $summary['variants']['updated']++;
                $items[] = ['type' => 'variant', 'item_id' => $variantId, 'status' => 'updated', 'source_price' => $sourcePrice['price'], 'price' => $price];
                $writes[] = ['kind' => 'variant', 'row' => $row, 'price' => $price, 'create' => null];
            }
        }
    }

    /**
     * @param  array<int, array{price: string, available: bool, reason: ?string}>  $source
     * @param  array<string, mixed>  $payload
     * @param  array<string, array<string, int>>  $summary
     * @param  list<array<string, mixed>>  $items
     * @param  list<array<string, mixed>>  $writes
     */
    private function planModifierOptions(
        SalesChannel $target,
        int $outletId,
        array $source,
        array $payload,
        bool $lock,
        array &$summary,
        array &$items,
        array &$writes,
    ): void {
        $targetRows = OutletModifierChannelPrice::query()
            ->where('outlet_id', $outletId)
            ->where('sales_channel_id', $target->id)
            ->whereIn('modifier_option_id', array_keys($source))
            ->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get()
            ->keyBy('modifier_option_id');

        $outletRows = OutletModifierOption::query()
            ->where('outlet_id', $outletId)
            ->whereHas('modifierOption')
            ->get();

        foreach ($outletRows as $outletRow) {
            $optionId = (int) $outletRow->modifier_option_id;
            $sourcePrice = $source[$optionId] ?? null;

            if ($sourcePrice === null) {
                $summary['modifier_options']['skipped']++;
                $items[] = ['type' => 'modifier_option', 'item_id' => $optionId, 'status' => 'skipped', 'reason' => 'no_source_price'];

                continue;
            }

            try {
                $price = $this->calculator->apply(
                    $sourcePrice['price'],
                    (string) $payload['markup_type'],
                    (string) $payload['markup_value'],
                    (string) ($payload['rounding_step'] ?? '0'),
                    (string) ($payload['rounding_mode'] ?? ChannelBulkPricingCalculator::ROUND_NEAREST),
                );
            } catch (InvalidArgumentException) {
                $summary['modifier_options']['skipped']++;
                $items[] = ['type' => 'modifier_option', 'item_id' => $optionId, 'status' => 'skipped', 'reason' => 'price_out_of_range'];

                continue;
            }

            $row = $targetRows->get($optionId);

            if ($row !== null && (string) $row->price_delta === $price) {
                $summary['modifier_options']['unchanged']++;
                $items[] = ['type' => 'modifier_option', 'item_id' => $optionId, 'status' => 'unchanged', 'source_price' => $sourcePrice['price'], 'price' => $price];

                continue;
            }

            if ($row === null) {
                $summary['modifier_options']['created']++;
                $items[] = ['type' => 'modifier_option', 'item_id' => $optionId, 'status' => 'created', 'source_price' => $sourcePrice['price'], 'price' => $price];
                $writes[] = ['kind' => 'modifier', 'row' => null, 'price' => $price, 'create' => [
                    'outlet_id' => $outletId,
                    'modifier_option_id' => $optionId,
                    'sales_channel_id' => $target->id,
                    'price_delta' => $price,
                    'is_available_on_channel' => $sourcePrice['available'],
                    'unavailable_reason' => $sourcePrice['reason'],
                    'version' => 1,
                ]];
            } else {
                $summary['modifier_options']['updated']++;
                $items[] = ['type' => 'modifier_option', 'item_id' => $optionId, 'status' => 'updated', 'source_price' => $sourcePrice['price'], 'price' => $price];
                $writes[] = ['kind' => 'modifier', 'row' => $row, 'price' => $price, 'create' => null];
            }
        }
    }

    /**
     * @return array{
     *     variants: array<int, array{price: string, available: bool, reason: ?string}>,
     *     options: array<int, array{price: string, available: bool, reason: ?string}>
     * }
     */
    private function sourcePrices(string $sourceRef, int $outletId, SalesChannel $target): array
    {
        if ($sourceRef === self::SOURCE_BASE) {
            return [
                'variants' => OutletProductVariant::query()->where('outlet_id', $outletId)->whereHas('productVariant')->get()
                    ->mapWithKeys(fn ($row) => [(int) $row->product_variant_id => [
                        'price' => (string) $row->price,
                        'available' => (bool) $row->is_available,
                        'reason' => $row->unavailable_reason,
                    ]])->all(),
                'options' => OutletModifierOption::query()->where('outlet_id', $outletId)->whereHas('modifierOption')->get()
                    ->mapWithKeys(fn ($row) => [(int) $row->modifier_option_id => [
                        'price' => (string) $row->price_delta,
                        'available' => (bool) $row->is_available,
                        'reason' => $row->unavailable_reason,
                    ]])->all(),
            ];
        }

        $source = SalesChannel::query()->where('code', $sourceRef)->first()
            ?? throw ValidationException::withMessages([
                'source_ref' => 'The source channel code is unknown.',
            ]);

        if ($source->id === $target->id) {
            throw ValidationException::withMessages([
                'source_ref' => 'The source channel must differ from the target channel.',
            ]);
        }

        return [
            'variants' => OutletVariantChannelPrice::query()
                ->where('outlet_id', $outletId)
                ->where('sales_channel_id', $source->id)
                ->get()
                ->mapWithKeys(fn ($row) => [(int) $row->product_variant_id => [
                    'price' => (string) $row->price,
                    'available' => (bool) $row->is_available_on_channel,
                    'reason' => $row->unavailable_reason,
                ]])->all(),
            'options' => OutletModifierChannelPrice::query()
                ->where('outlet_id', $outletId)
                ->where('sales_channel_id', $source->id)
                ->get()
                ->mapWithKeys(fn ($row) => [(int) $row->modifier_option_id => [
                    'price' => (string) $row->price_delta,
                    'available' => (bool) $row->is_available_on_channel,
                    'reason' => $row->unavailable_reason,
                ]])->all(),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $writes
     */
    private function apply(array $writes, User $user): void
    {
        foreach ($writes as $write) {
            if ($write['kind'] === 'variant') {
                /** @var OutletVariantChannelPrice|null $row */
                $row = $write['row'];

                if ($row === null) {
                    /** @var array<string, mixed> $create */
                    $create = $write['create'];
                    OutletVariantChannelPrice::query()->create([...$create, 'updated_by' => $user->id]);
                } else {
                    $row->update(['price' => (string) $write['price'], 'updated_by' => $user->id]);
                    $row->increment('version');
                }

                continue;
            }

            /** @var OutletModifierChannelPrice|null $row */
            $row = $write['row'];

            if ($row === null) {
                /** @var array<string, mixed> $create */
                $create = $write['create'];
                OutletModifierChannelPrice::query()->create([...$create, 'updated_by' => $user->id]);
            } else {
                $row->update(['price_delta' => (string) $write['price'], 'updated_by' => $user->id]);
                $row->increment('version');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function fingerprint(SalesChannel $target, array $payload, User $user): string
    {
        return hash('sha256', json_encode(
            $this->canonicalize([...$this->canonicalParameters($target, $payload), 'user_id' => $user->id]),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        ));
    }

    /**
     * Canonical payload: stable key order and normalized numeric strings, so
     * `10` and `10.00` fingerprint identically.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function canonicalParameters(SalesChannel $target, array $payload): array
    {
        return $this->canonicalize([
            'outlet_id' => $this->outletContext->id(),
            'target_sales_channel_id' => $target->id,
            'scope' => $payload['scope'],
            'source_ref' => $payload['source_ref'],
            'markup_type' => $payload['markup_type'],
            'markup_value' => BcMath::round((string) $payload['markup_value'], BcMath::MONEY_SCALE),
            'rounding_step' => BcMath::normalize((string) ($payload['rounding_step'] ?? '0')),
            'rounding_mode' => $payload['rounding_mode'] ?? ChannelBulkPricingCalculator::ROUND_NEAREST,
            'reason' => $payload['reason'] ?? null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function canonicalize(array $data): array
    {
        ksort($data);

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->canonicalize($value);
            }
        }

        return $data;
    }
}
