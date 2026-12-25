<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Models\OrderPayment;
use App\Models\Outlet;
use App\Models\PaymentIntent;
use App\Models\PaymentSettlementBatch;
use App\Models\PaymentSettlementLine;
use App\Models\User;
use App\Support\BcMath;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Daily provider settlement CSV matching (PRD-SR-PAY-003 §4.8, §8.3).
 */
final class PaymentSettlementImportService
{
    /**
     * @return array{batch: PaymentSettlementBatch, duplicates: bool}
     */
    public function import(UploadedFile $file, string $provider, string $settlementDate, int $outletId, User $actor): array
    {
        $raw = (string) file_get_contents($file->getRealPath());
        $hash = hash('sha256', $raw);

        if (PaymentSettlementBatch::query()->where('file_sha256', $hash)->exists()) {
            throw ValidationException::withMessages([
                'file' => ['This settlement CSV file has already been uploaded.'],
            ]);
        }

        $rows = $this->parseCsv($raw);

        if ($rows === []) {
            throw ValidationException::withMessages([
                'file' => ['The settlement CSV has no transaction rows.'],
            ]);
        }

        $outlet = Outlet::query()->findOrFail($outletId);

        return [
            'batch' => DB::transaction(function () use ($rows, $file, $provider, $settlementDate, $outletId, $outlet, $actor, $hash): PaymentSettlementBatch {
                $providerOrderIds = [];

                foreach ($rows as $row) {
                    $providerOrderIds[] = $row['merchant_order_id'];
                }

                $batch = PaymentSettlementBatch::query()->create([
                    'outlet_id' => $outletId,
                    'provider' => $provider,
                    'settlement_date' => $settlementDate,
                    'source_filename' => mb_substr($file->getClientOriginalName(), 0, 255),
                    'file_sha256' => $hash,
                    'provider_gross_total' => $this->sum($rows, 'gross'),
                    'provider_mdr_total' => $this->sum($rows, 'mdr'),
                    'provider_net_total' => $this->sum($rows, 'net'),
                    'matched_count' => 0,
                    'mismatch_count' => 0,
                    'uploaded_by_user_id' => $actor->id,
                ]);

                $matched = 0;
                $mismatch = 0;

                foreach ($rows as $row) {
                    [$status, $intent] = $this->matchRow($outletId, $provider, $row);

                    PaymentSettlementLine::query()->create([
                        'batch_id' => $batch->id,
                        'merchant_order_id' => $row['merchant_order_id'],
                        'external_payment_id' => $row['external_payment_id'],
                        'payment_intent_id' => $intent?->id,
                        'provider_gross_amount' => $row['gross'],
                        'provider_mdr_amount' => $row['mdr'],
                        'provider_net_amount' => $row['net'],
                        'provider_settled_at' => $row['settled_at'],
                        'match_status' => $status,
                    ]);

                    if ($status === PaymentSettlementLine::MATCH_MATCHED && $intent instanceof PaymentIntent) {
                        $matched++;
                        DB::table('payment_intents')->where('id', $intent->id)->update([
                            'actual_mdr_amount' => $row['mdr'],
                            'updated_at' => now(),
                        ]);
                    } else {
                        $mismatch++;
                    }
                }

                // POS transactions settled in this outlet/date but absent from payout CSV.
                $start = CarbonImmutable::parse($settlementDate, $outlet->timezone)->startOfDay()->utc();
                $end = $start->addDay();
                $missing = PaymentIntent::query()
                    ->where('outlet_id', $outletId)
                    ->where('provider', $provider)
                    ->whereIn('status', [
                        PaymentIntent::STATUS_CAPTURED,
                        PaymentIntent::STATUS_SETTLED,
                        PaymentIntent::STATUS_CAPTURED_UNSETTLED,
                    ])
                    ->where('captured_at', '>=', $start)
                    ->where('captured_at', '<', $end)
                    ->whereNotIn('merchant_order_id', $providerOrderIds)
                    ->orderBy('id')
                    ->get();

                foreach ($missing as $intent) {
                    $gross = BcMath::round((string) ($intent->captured_amount ?? $intent->amount), BcMath::MONEY_SCALE);
                    $mdr = BcMath::round((string) ($intent->estimated_mdr_amount ?? '0.00'), BcMath::MONEY_SCALE);
                    $net = BcMath::round(bcsub($gross, $mdr, BcMath::SCALE), BcMath::MONEY_SCALE);

                    PaymentSettlementLine::query()->create([
                        'batch_id' => $batch->id,
                        'merchant_order_id' => $intent->merchant_order_id,
                        'external_payment_id' => $intent->external_payment_id,
                        'payment_intent_id' => $intent->id,
                        'provider_gross_amount' => $gross,
                        'provider_mdr_amount' => $mdr,
                        'provider_net_amount' => $net,
                        'provider_settled_at' => null,
                        'match_status' => PaymentSettlementLine::MATCH_MISSING_IN_PROVIDER,
                    ]);
                    $mismatch++;
                }

                $batch->update([
                    'matched_count' => $matched,
                    'mismatch_count' => $mismatch,
                ]);

                return $batch->load('lines');
            }),
            'duplicates' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{0: string, 1: ?PaymentIntent}
     */
    private function matchRow(int $outletId, string $provider, array $row): array
    {
        $intent = PaymentIntent::query()
            ->where('outlet_id', $outletId)
            ->where('provider', $provider)
            ->where('merchant_order_id', $row['merchant_order_id'])
            ->first();

        if (! $intent instanceof PaymentIntent && $row['external_payment_id'] !== null) {
            $intent = PaymentIntent::query()
                ->where('outlet_id', $outletId)
                ->where('provider', $provider)
                ->where('external_payment_id', $row['external_payment_id'])
                ->first();
        }

        if (! $intent instanceof PaymentIntent) {
            return [PaymentSettlementLine::MATCH_MISSING_IN_POS, null];
        }

        $expectedGross = BcMath::round((string) ($intent->captured_amount ?? $intent->amount), BcMath::MONEY_SCALE);

        if (bccomp($row['gross'], $expectedGross, BcMath::MONEY_SCALE) !== 0) {
            return [PaymentSettlementLine::MATCH_AMOUNT_MISMATCH, $intent];
        }

        $orderMdr = OrderPayment::query()->where('payment_intent_id', $intent->id)->value('mdr_amount');
        $expectedMdr = $orderMdr ?? $intent->estimated_mdr_amount;

        if ($expectedMdr !== null) {
            if (bccomp($row['mdr'], BcMath::round((string) $expectedMdr, BcMath::MONEY_SCALE), BcMath::MONEY_SCALE) !== 0) {
                return [PaymentSettlementLine::MATCH_MDR_MISMATCH, $intent];
            }
        } elseif (bccomp($row['mdr'], '0.00', BcMath::MONEY_SCALE) !== 0) {
            return [PaymentSettlementLine::MATCH_MDR_MISMATCH, $intent];
        }

        return [PaymentSettlementLine::MATCH_MATCHED, $intent];
    }

    /**
     * @return list<array{merchant_order_id: string, external_payment_id: ?string, gross: string, mdr: string, net: string, settled_at: ?CarbonImmutable}>
     */
    private function parseCsv(string $raw): array
    {
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $raw);
        rewind($handle);
        $header = fgetcsv($handle);

        if (! is_array($header)) {
            fclose($handle);

            return [];
        }

        $map = [];

        foreach ($header as $index => $column) {
            $normalized = strtolower(trim((string) $column));
            $normalized = str_replace([' ', '-'], '_', $normalized);

            if (in_array($normalized, ['merchant_order_id', 'order_id'], true)) {
                $map['order'] = $index;
            } elseif (in_array($normalized, ['external_payment_id', 'transaction_id'], true)) {
                $map['external'] = $index;
            } elseif (in_array($normalized, ['gross_amount', 'gross'], true)) {
                $map['gross'] = $index;
            } elseif (in_array($normalized, ['mdr_amount', 'mdr'], true)) {
                $map['mdr'] = $index;
            } elseif (in_array($normalized, ['net_amount', 'net_settlement_amount', 'net'], true)) {
                $map['net'] = $index;
            } elseif (in_array($normalized, ['settled_at', 'settlement_time', 'provider_settled_at'], true)) {
                $map['settled_at'] = $index;
            }
        }

        if (! isset($map['order'], $map['gross'])) {
            fclose($handle);
            throw ValidationException::withMessages([
                'file' => ['CSV must contain merchant_order_id/order_id and gross_amount columns.'],
            ]);
        }

        $rows = [];
        $line = 1;

        while (($values = fgetcsv($handle)) !== false) {
            $line++;

            if ($values === [null] || trim(implode('', array_map('strval', $values))) === '') {
                continue;
            }

            $orderId = trim((string) ($values[$map['order']] ?? ''));

            if ($orderId === '') {
                fclose($handle);
                throw ValidationException::withMessages(['file' => ["CSV row {$line} is missing merchant_order_id."]]);
            }

            $gross = $this->money($values[$map['gross']] ?? null);

            if ($gross === null) {
                fclose($handle);
                throw ValidationException::withMessages(['file' => ["CSV row {$line} has an invalid gross_amount."]]);
            }

            $mdr = isset($map['mdr'])
                ? ($this->money($values[$map['mdr']] ?? null) ?? '0.00')
                : '0.00';
            $net = isset($map['net'])
                ? ($this->money($values[$map['net']] ?? null) ?? BcMath::round(bcsub($gross, $mdr, BcMath::SCALE), BcMath::MONEY_SCALE))
                : BcMath::round(bcsub($gross, $mdr, BcMath::SCALE), BcMath::MONEY_SCALE);
            $external = isset($map['external']) ? trim((string) ($values[$map['external']] ?? '')) : null;
            $settledAt = null;

            if (isset($map['settled_at']) && trim((string) ($values[$map['settled_at']] ?? '')) !== '') {
                try {
                    $settledAt = CarbonImmutable::parse(trim((string) $values[$map['settled_at']]));
                } catch (\Throwable) {
                    fclose($handle);
                    throw ValidationException::withMessages(['file' => ["CSV row {$line} has an invalid settled_at."]]);
                }
            }

            $rows[] = [
                'merchant_order_id' => $orderId,
                'external_payment_id' => $external !== '' ? $external : null,
                'gross' => $gross,
                'mdr' => $mdr,
                'net' => $net,
                'settled_at' => $settledAt,
            ];
        }

        fclose($handle);

        return $rows;
    }

    private function money(mixed $value): ?string
    {
        $raw = trim((string) ($value ?? ''));

        if ($raw === '' || ! is_numeric($raw) || bccomp(BcMath::normalize($raw), '0', BcMath::SCALE) < 0) {
            return null;
        }

        return BcMath::round($raw, BcMath::MONEY_SCALE);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function sum(array $rows, string $key): string
    {
        $sum = '0';

        foreach ($rows as $row) {
            $sum = bcadd($sum, (string) $row[$key], BcMath::SCALE);
        }

        return BcMath::round($sum, BcMath::MONEY_SCALE);
    }
}
