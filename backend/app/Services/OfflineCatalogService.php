<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Repositories\OutletPaymentSettingRepositoryInterface;
use App\Models\Outlet;
use App\Models\OutletSalesChannel;
use App\Models\PosDevice;
use App\Models\SalesChannel;
use Illuminate\Support\Collection;

/**
 * Zero-cost bootstrap snapshot for the POS offline outbox
 * (PRD-SR-OFF-001).
 *
 * Deliberately exposes only selling data: product names, prices, modifiers,
 * taxes/service charge and the offline-eligible payment methods (cash and
 * manual EDC). Cost fields, HPP/WAC and suppliers never cross this boundary.
 */
final class OfflineCatalogService
{
    public const SESSION_MAX_HOURS = 24;

    public const OFFLINE_PAYMENT_METHODS = ['cash', 'edc_debit', 'edc_credit'];

    public function __construct(
        private readonly PosCatalogService $catalog,
        private readonly OutletPaymentSettingRepositoryInterface $paymentSettings,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function bootstrap(Outlet $outlet, ?PosDevice $device = null): array
    {
        $channels = $this->directChannels($outlet);

        $channelPayloads = [];
        $catalogs = [];
        $defaultTaxConfig = null;

        foreach ($channels as $channel) {
            $config = $this->outletConfig($channel, (int) $outlet->id);
            $taxConfig = $this->taxConfig($config);
            $defaultTaxConfig ??= $taxConfig;

            $products = $this->normalizeProducts($this->catalog->snapshotProducts($channel));
            $categories = $this->catalog->categories($channel)
                ->map(static fn ($category): array => [
                    'id' => (int) $category->id,
                    'name' => (string) $category->name,
                ])
                ->sortBy('id')
                ->values()
                ->all();

            $channelPayloads[] = [
                'id' => (int) $channel->id,
                'code' => (string) $channel->code,
                'name' => (string) $channel->name,
                'channel_type' => (string) $channel->channel_type,
                'tax_config' => $taxConfig,
            ];
            $catalogs[(string) $channel->id] = [
                'products' => $products,
                'categories' => $categories,
            ];
        }

        $settings = $this->paymentSettings->forOutlet((int) $outlet->id);
        $enabledMethods = $settings->enabled_payment_methods ?? [];
        $paymentMethods = array_values(array_filter(
            self::OFFLINE_PAYMENT_METHODS,
            static fn (string $method): bool => in_array($method, $enabledMethods, true),
        ));
        $paymentConfig = [
            'cash_rounding_mode' => (string) $settings->cash_rounding_mode,
            'require_reference_for_edc' => (bool) $settings->require_reference_for_edc,
            'max_split_payments' => (int) $settings->max_split_payments,
        ];

        $taxConfig = $defaultTaxConfig ?? [
            'tax_rate_percent' => '0.00',
            'service_charge_rate_percent' => '0.00',
            'tax_inclusive' => false,
            'service_charge_taxable' => false,
        ];

        $defaultChannelId = $channels->first()?->id !== null ? (string) $channels->first()->id : null;
        $defaultCatalog = $defaultChannelId !== null
            ? $catalogs[$defaultChannelId]
            : ['products' => [], 'categories' => []];

        $snapshot = [
            'outlet' => [
                'id' => (int) $outlet->id,
                'code' => (string) $outlet->code,
                'name' => (string) $outlet->name,
                'timezone' => (string) $outlet->timezone,
            ],
            'channels' => $channelPayloads,
            'tax_config' => $taxConfig,
            'payment_methods' => $paymentMethods,
            'payment_config' => $paymentConfig,
            'categories' => $defaultCatalog['categories'],
            'products' => $defaultCatalog['products'],
            'catalogs' => $catalogs,
        ];

        $catalogVersion = hash('sha256', json_encode(
            $this->canonicalize($snapshot),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ));

        $now = now();

        if ($device !== null && (int) $device->outlet_id === (int) $outlet->id) {
            $device->forceFill([
                'last_catalog_version' => $catalogVersion,
                'last_seen_at' => $now,
            ])->save();
        }

        return array_merge([
            'catalog_version' => $catalogVersion,
            'server_time' => $now->toIso8601String(),
            'offline_session_max_hours' => self::SESSION_MAX_HOURS,
        ], $snapshot);
    }

    /**
     * @return Collection<int, SalesChannel>
     */
    private function directChannels(Outlet $outlet): Collection
    {
        return SalesChannel::query()
            ->active()
            ->where('channel_type', SalesChannel::TYPE_DIRECT)
            ->whereHas('outletConfigs', fn ($query) => $query
                ->where('outlet_id', $outlet->id)
                ->where('is_active', true))
            ->ordered()
            ->orderBy('id')
            ->get();
    }

    private function outletConfig(SalesChannel $channel, int $outletId): OutletSalesChannel
    {
        /** @var OutletSalesChannel $config */
        $config = OutletSalesChannel::query()
            ->where('outlet_id', $outletId)
            ->where('sales_channel_id', $channel->id)
            ->firstOrFail();

        return $config;
    }

    /**
     * @return array<string, mixed>
     */
    private function taxConfig(OutletSalesChannel $config): array
    {
        return [
            'tax_rate_percent' => (string) $config->tax_rate_percent,
            'service_charge_rate_percent' => (string) $config->service_charge_rate_percent,
            'tax_inclusive' => (bool) $config->tax_inclusive,
            'service_charge_taxable' => (bool) $config->service_charge_taxable,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $products
     * @return list<array<string, mixed>>
     */
    private function normalizeProducts(array $products): array
    {
        usort($products, static fn (array $a, array $b): int => ((int) $a['id']) <=> ((int) $b['id']));

        return array_map(static function (array $product): array {
            $variants = $product['variants'];
            usort($variants, static fn (array $a, array $b): int => ((int) $a['id']) <=> ((int) $b['id']));

            $product['variants'] = array_map(static function (array $variant): array {
                $groups = $variant['modifier_groups'];
                usort($groups, static fn (array $a, array $b): int => ((int) $a['id']) <=> ((int) $b['id']));

                $variant['modifier_groups'] = array_map(static function (array $group): array {
                    $options = $group['options'];
                    usort($options, static fn (array $a, array $b): int => ((int) $a['id']) <=> ((int) $b['id']));
                    $group['options'] = $options;

                    return $group;
                }, $groups);

                return $variant;
            }, $variants);

            return $product;
        }, $products);
    }

    private function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(fn (mixed $item): mixed => $this->canonicalize($item), $value);
        }

        ksort($value);

        foreach ($value as $key => $item) {
            $value[$key] = $this->canonicalize($item);
        }

        return $value;
    }
}
