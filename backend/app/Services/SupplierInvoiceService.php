<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\Role;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\PurchasingConflictException;
use App\Models\Outlet;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchasingEvent;
use App\Models\RawMaterial;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceItem;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Support\BcMath;
use App\Support\RequestFingerprint;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Supplier invoice 3-way match, payments and AP aging (PRD-SR-PUR-001 v1).
 *
 * Lock order (invoice/payment):
 * outlets -> purchase_orders -> purchase_order_items (id ASC)
 * -> supplier_invoices -> supplier_payments.
 * This service never locks raw_materials or outlet_ingredients: invoices are
 * financial documents and never revalue inventory retroactively.
 */
final class SupplierInvoiceService
{
    public const EXPORT_LIMIT = 10000;

    public const BUCKET_NOT_DUE = 'not_due';

    public const BUCKET_1_7 = 'overdue_1_7';

    public const BUCKET_8_30 = 'overdue_8_30';

    public const BUCKET_31_60 = 'overdue_31_60';

    public const BUCKET_61_PLUS = 'overdue_61_plus';

    public const BUCKETS = [
        self::BUCKET_NOT_DUE,
        self::BUCKET_1_7,
        self::BUCKET_8_30,
        self::BUCKET_31_60,
        self::BUCKET_61_PLUS,
    ];

    public function __construct(private readonly PurchasingService $purchasing) {}

    // ==========================================
    // SUPPLIER INVOICES
    // ==========================================

    /**
     * @param  array<string, mixed>  $filters
     */
    public function getInvoices(int $outletId, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = $this->invoiceFilterQuery($outletId, $filters)
            ->with($this->invoiceRelations())
            ->orderByDesc('invoice_date')
            ->orderByDesc('id');

        return $query->paginate(max(1, $perPage));
    }

    public function findInvoice(int $id, int $outletId): SupplierInvoice
    {
        $invoice = SupplierInvoice::query()
            ->where('outlet_id', $outletId)
            ->whereKey($id)
            ->with([...$this->invoiceRelations(), 'payments.createdBy', 'payments.voidedBy'])
            ->first();

        if (! $invoice instanceof SupplierInvoice) {
            throw (new ModelNotFoundException)->setModel(SupplierInvoice::class, [$id]);
        }

        return $invoice;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createInvoice(int $outletId, array $data, User $actor): SupplierInvoice
    {
        $this->assertManager($actor);

        $invoiceNumber = trim((string) ($data['invoice_number'] ?? ''));
        if ($invoiceNumber === '' || mb_strlen($invoiceNumber) > 80) {
            throw ValidationException::withMessages([
                'invoice_number' => ['Invoice number is required (max 80 characters).'],
            ]);
        }
        $normalized = $this->normalizeInvoiceNumber($invoiceNumber);
        $poId = (int) ($data['purchase_order_id'] ?? 0);
        if ($poId <= 0) {
            throw ValidationException::withMessages([
                'purchase_order_id' => ['The selected purchase order is required.'],
            ]);
        }
        $rawItems = $data['items'] ?? null;
        if (! is_array($rawItems) || $rawItems === []) {
            throw ValidationException::withMessages([
                'items' => ['A supplier invoice needs at least one item.'],
            ]);
        }

        try {
            return DB::transaction(function () use ($outletId, $data, $actor, $invoiceNumber, $normalized, $poId, $rawItems): SupplierInvoice {
                $outlet = Outlet::query()->whereKey($outletId)->lockForUpdate()->first();
                if (! $outlet instanceof Outlet || ! $outlet->is_active) {
                    abort(409, 'outlet_inactive');
                }

                $po = PurchaseOrder::query()
                    ->where('outlet_id', $outletId)
                    ->whereKey($poId)
                    ->lockForUpdate()
                    ->first();
                if (! $po instanceof PurchaseOrder) {
                    throw ValidationException::withMessages([
                        'purchase_order_id' => ['The selected purchase order does not exist for this outlet.'],
                    ]);
                }

                $poItems = PurchaseOrderItem::query()
                    ->where('purchase_order_id', $po->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $existingNumber = SupplierInvoice::query()
                    ->where('supplier_id', $po->supplier_id)
                    ->where('normalized_invoice_number', $normalized)
                    ->where('status', '<>', SupplierInvoice::STATUS_VOIDED)
                    ->lockForUpdate()
                    ->first();
                if ($existingNumber instanceof SupplierInvoice) {
                    throw PurchasingConflictException::duplicateInvoiceNumber($normalized);
                }

                $invoiceDate = $this->resolveDate($data['invoice_date'] ?? null, $outlet->timezone);
                if (isset($data['due_date']) && $data['due_date'] !== '') {
                    $dueDate = $this->resolveDate($data['due_date'], $outlet->timezone);
                    if (strcmp($dueDate, $invoiceDate) < 0) {
                        throw ValidationException::withMessages([
                            'due_date' => ['Due date must be on or after the invoice date.'],
                        ]);
                    }
                } else {
                    $dueDate = CarbonImmutable::parse($invoiceDate, $outlet->timezone)
                        ->addDays((int) $po->payment_terms_days_snapshot)
                        ->format('Y-m-d');
                }

                $seenPoItems = [];
                $exceeds = [];
                $lineRows = [];
                $subtotalGross = '0';
                $discountTotal = '0';
                $dppTotal = '0';
                $taxTotal = '0';
                $grandTotal = '0';
                $priceVarianceTotal = '0';

                foreach (array_values($rawItems) as $index => $rawItem) {
                    if (! is_array($rawItem)) {
                        throw ValidationException::withMessages([
                            "items.{$index}" => ['Each invoice item must be an object.'],
                        ]);
                    }
                    $poItemId = (int) ($rawItem['purchase_order_item_id'] ?? 0);
                    $poItem = $poItems->get($poItemId);
                    if (! $poItem instanceof PurchaseOrderItem) {
                        throw ValidationException::withMessages([
                            "items.{$index}.purchase_order_item_id" => ['The selected purchase order item is invalid.'],
                        ]);
                    }
                    if (in_array($poItemId, $seenPoItems, true)) {
                        throw ValidationException::withMessages([
                            "items.{$index}.purchase_order_item_id" => ['Each purchase order item may only appear once per invoice.'],
                        ]);
                    }
                    $seenPoItems[] = $poItemId;

                    $billedQty = $this->roundQty((string) ($rawItem['billed_input_qty'] ?? '0'));
                    if (bccomp($billedQty, '0', 4) <= 0) {
                        throw ValidationException::withMessages([
                            "items.{$index}.billed_input_qty" => ['Billed quantity must be greater than zero.'],
                        ]);
                    }
                    $available = BcMath::round(
                        bcsub((string) $poItem->received_input_qty, (string) $poItem->invoiced_input_qty, 8),
                        4
                    );
                    if (bccomp($billedQty, $available, 4) > 0) {
                        $material = RawMaterial::withTrashed()->find($poItem->raw_material_id);
                        $exceeds[] = [
                            'purchase_order_item_id' => (int) $poItem->id,
                            'raw_material_id' => (int) $poItem->raw_material_id,
                            'sku' => $material instanceof RawMaterial ? (string) $material->sku : '',
                            'available' => $available,
                            'requested' => $billedQty,
                        ];

                        continue;
                    }

                    $price = array_key_exists('unit_price_gross', $rawItem) && $rawItem['unit_price_gross'] !== null && $rawItem['unit_price_gross'] !== ''
                        ? BcMath::round((string) $rawItem['unit_price_gross'], 2)
                        : BcMath::round((string) $poItem->unit_price_gross, 2);
                    if (bccomp($price, '0', 2) <= 0) {
                        throw ValidationException::withMessages([
                            "items.{$index}.unit_price_gross" => ['Unit price must be greater than zero.'],
                        ]);
                    }

                    if (array_key_exists('line_discount_total', $rawItem) && $rawItem['line_discount_total'] !== null && $rawItem['line_discount_total'] !== '') {
                        $discount = BcMath::round((string) $rawItem['line_discount_total'], 2);
                        if (bccomp($discount, '0', 2) < 0) {
                            throw ValidationException::withMessages([
                                "items.{$index}.line_discount_total" => ['Line discount cannot be negative.'],
                            ]);
                        }
                    } else {
                        $discount = BcMath::round(
                            bcdiv(
                                bcmul((string) $poItem->line_discount_total, $billedQty, BcMath::SCALE),
                                (string) $poItem->ordered_input_qty,
                                BcMath::SCALE
                            ),
                            2
                        );
                    }

                    $line = $this->purchasing->calculateDocumentLine(
                        $billedQty,
                        $price,
                        $discount,
                        (string) $po->tax_percent_snapshot,
                        (bool) $po->is_tax_inclusive,
                        (string) $po->tax_treatment,
                    );

                    $poDppUnit = bcdiv((string) $poItem->line_net_before_tax, (string) $poItem->ordered_input_qty, BcMath::SCALE);
                    $billedDppUnit = bcdiv($line['dpp'], $billedQty, BcMath::SCALE);
                    $priceVariance = BcMath::round(
                        bcmul(bcsub($billedDppUnit, $poDppUnit, BcMath::SCALE), $billedQty, BcMath::SCALE),
                        2
                    );

                    $lineGross = BcMath::round(bcmul($billedQty, $price, BcMath::SCALE), 2);
                    $subtotalGross = bcadd($subtotalGross, $lineGross, BcMath::SCALE);
                    $discountTotal = bcadd($discountTotal, $line['discount'], BcMath::SCALE);
                    $dppTotal = bcadd($dppTotal, $line['dpp'], BcMath::SCALE);
                    $taxTotal = bcadd($taxTotal, $line['tax'], BcMath::SCALE);
                    $grandTotal = bcadd($grandTotal, $line['total_gross'], BcMath::SCALE);
                    $priceVarianceTotal = bcadd($priceVarianceTotal, $priceVariance, BcMath::SCALE);

                    $lineRows[] = [
                        'purchase_order_item_id' => (int) $poItem->id,
                        'raw_material_id' => (int) $poItem->raw_material_id,
                        'billed_input_qty' => $billedQty,
                        'po_unit_price_gross_snapshot' => BcMath::round((string) $poItem->unit_price_gross, 2),
                        'billed_unit_price_gross' => $price,
                        'line_discount_total' => $line['discount'],
                        'line_net_before_tax' => $line['dpp'],
                        'line_tax_amount' => $line['tax'],
                        'line_total_gross' => $line['total_gross'],
                        'line_capitalizable_cost_total' => $line['capitalizable'],
                        'price_variance' => $priceVariance,
                        'notes' => $this->nullableText($rawItem['notes'] ?? null),
                    ];
                }

                if ($exceeds !== []) {
                    throw PurchasingConflictException::invoiceExceedsReceipt($exceeds);
                }

                $priceVarianceTotal = BcMath::round($priceVarianceTotal, 2);
                $varianceReason = $this->nullableText($data['variance_reason'] ?? null);
                if (bccomp($priceVarianceTotal, '0', 2) !== 0) {
                    if ($varianceReason === null) {
                        throw ValidationException::withMessages([
                            'variance_reason' => ['A variance reason is required when the invoice price differs from the purchase order (before PPN).'],
                        ]);
                    }
                    if (mb_strlen($varianceReason) < 3) {
                        throw ValidationException::withMessages([
                            'variance_reason' => ['Variance reason must be at least 3 characters.'],
                        ]);
                    }
                }

                $invoice = SupplierInvoice::query()->create([
                    'invoice_number' => $invoiceNumber,
                    'normalized_invoice_number' => $normalized,
                    'outlet_id' => $outletId,
                    'supplier_id' => (int) $po->supplier_id,
                    'purchase_order_id' => (int) $po->id,
                    'status' => SupplierInvoice::STATUS_UNPAID,
                    'invoice_date' => $invoiceDate,
                    'due_date' => $dueDate,
                    'payment_terms_days_snapshot' => (int) $po->payment_terms_days_snapshot,
                    'tax_treatment' => (string) $po->tax_treatment,
                    'tax_percent_snapshot' => (string) $po->tax_percent_snapshot,
                    'is_tax_inclusive' => (bool) $po->is_tax_inclusive,
                    'subtotal_gross' => BcMath::round($subtotalGross, 2),
                    'discount_total' => BcMath::round($discountTotal, 2),
                    'dpp_total' => BcMath::round($dppTotal, 2),
                    'tax_total' => BcMath::round($taxTotal, 2),
                    'grand_total' => BcMath::round($grandTotal, 2),
                    'price_variance_total' => $priceVarianceTotal,
                    'paid_amount' => '0.00',
                    'variance_reason' => $varianceReason,
                    'notes' => $this->nullableText($data['notes'] ?? null),
                    'created_by' => $actor->id,
                    'version' => 1,
                ]);

                foreach ($lineRows as $lineRow) {
                    SupplierInvoiceItem::query()->create([
                        ...$lineRow,
                        'supplier_invoice_id' => $invoice->id,
                    ]);

                    /** @var PurchaseOrderItem $poItem */
                    $poItem = $poItems->get($lineRow['purchase_order_item_id']);
                    $newInvoiced = BcMath::round(
                        bcadd((string) $poItem->invoiced_input_qty, $lineRow['billed_input_qty'], BcMath::SCALE),
                        4
                    );
                    $poItem->update(['invoiced_input_qty' => $newInvoiced]);
                }

                $this->purchasing->recordEvent(
                    $outletId,
                    PurchasingEvent::ENTITY_SUPPLIER_INVOICE,
                    (int) $invoice->id,
                    PurchasingEvent::EVENT_CREATED,
                    $actor,
                    [
                        'invoice_number' => $invoice->invoice_number,
                        'normalized_invoice_number' => $invoice->normalized_invoice_number,
                        'grand_total' => (string) $invoice->grand_total,
                        'price_variance_total' => (string) $invoice->price_variance_total,
                        'item_count' => count($lineRows),
                    ],
                );

                return $this->findInvoice((int) $invoice->id, $outletId);
            });
        } catch (QueryException $exception) {
            if (($exception->errorInfo[0] ?? null) === '23505' && str_contains($exception->getMessage(), 'supplier_invoices_supplier_active_number_unique')) {
                throw PurchasingConflictException::duplicateInvoiceNumber($normalized);
            }

            throw $exception;
        }
    }

    public function voidInvoice(int $id, int $outletId, int $expectedVersion, string $reason, User $actor): SupplierInvoice
    {
        $this->assertManager($actor);
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => ['A void reason of at least 3 characters is required.']]);
        }

        $probe = SupplierInvoice::query()->where('outlet_id', $outletId)->whereKey($id)->first();
        if (! $probe instanceof SupplierInvoice) {
            throw (new ModelNotFoundException)->setModel(SupplierInvoice::class, [$id]);
        }

        return DB::transaction(function () use ($id, $outletId, $expectedVersion, $reason, $actor, $probe): SupplierInvoice {
            $outlet = Outlet::query()->whereKey($outletId)->lockForUpdate()->first();
            if (! $outlet instanceof Outlet || ! $outlet->is_active) {
                abort(409, 'outlet_inactive');
            }
            $po = PurchaseOrder::query()->whereKey($probe->purchase_order_id)->lockForUpdate()->firstOrFail();
            $poItems = PurchaseOrderItem::query()
                ->where('purchase_order_id', $po->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $invoice = SupplierInvoice::query()
                ->where('outlet_id', $outletId)
                ->whereKey($id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($invoice->status === SupplierInvoice::STATUS_VOIDED) {
                throw PurchasingConflictException::invalidStatus('Supplier invoice', $invoice->status, 'be voided');
            }
            if ((int) $invoice->version !== $expectedVersion) {
                throw PurchasingConflictException::versionConflict('supplier invoice', $expectedVersion, (int) $invoice->version);
            }
            if (bccomp((string) $invoice->paid_amount, '0', 2) !== 0) {
                throw PurchasingConflictException::invoiceNotVoidable('Supplier invoice has payments recorded and cannot be voided.');
            }

            $items = SupplierInvoiceItem::query()
                ->where('supplier_invoice_id', $invoice->id)
                ->orderBy('purchase_order_item_id')
                ->get();
            foreach ($items as $item) {
                $poItem = $poItems->get((int) $item->purchase_order_item_id);
                if (! $poItem instanceof PurchaseOrderItem) {
                    continue;
                }
                $restored = BcMath::round(
                    bcsub((string) $poItem->invoiced_input_qty, (string) $item->billed_input_qty, BcMath::SCALE),
                    4
                );
                if (bccomp($restored, '0', 4) < 0) {
                    $restored = '0.0000';
                }
                $poItem->update(['invoiced_input_qty' => $restored]);
            }

            $invoice->update([
                'status' => SupplierInvoice::STATUS_VOIDED,
                'void_reason' => $reason,
                'voided_by' => $actor->id,
                'voided_at' => now(),
                'version' => (int) $invoice->version + 1,
            ]);

            $this->purchasing->recordEvent(
                $outletId,
                PurchasingEvent::ENTITY_SUPPLIER_INVOICE,
                (int) $invoice->id,
                PurchasingEvent::EVENT_VOIDED,
                $actor,
                [
                    'reason' => $reason,
                    'version' => (int) $invoice->version,
                ],
            );

            return $this->findInvoice((int) $invoice->id, $outletId);
        });
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{count:int, headers:list<string>, rows:list<array<string,mixed>>, text_columns:list<string>}
     */
    public function exportInvoices(int $outletId, array $filters = []): array
    {
        $query = $this->invoiceFilterQuery($outletId, $filters)
            ->with(['supplier', 'purchaseOrder'])
            ->orderByDesc('invoice_date')
            ->orderByDesc('id');

        $count = (int) (clone $query)->count();
        if ($count > self::EXPORT_LIMIT) {
            return ['count' => $count, 'headers' => [], 'rows' => [], 'text_columns' => []];
        }

        $headers = [
            'invoice_number', 'supplier_code', 'supplier_name', 'purchase_order_number',
            'status', 'invoice_date', 'due_date', 'tax_treatment', 'tax_percent',
            'is_tax_inclusive', 'subtotal_gross', 'discount_total', 'dpp_total', 'tax_total',
            'grand_total', 'price_variance_total', 'variance_reason', 'paid_amount',
            'remaining_amount', 'notes', 'void_reason',
        ];
        $rows = [];
        foreach ($query->get() as $invoice) {
            $remaining = BcMath::round(bcsub((string) $invoice->grand_total, (string) $invoice->paid_amount, BcMath::SCALE), 2);
            $rows[] = [
                'invoice_number' => $invoice->invoice_number,
                'supplier_code' => $invoice->supplier->code,
                'supplier_name' => $invoice->supplier->name,
                'purchase_order_number' => $invoice->purchaseOrder->po_number,
                'status' => $invoice->status,
                'invoice_date' => $invoice->invoice_date->toDateString(),
                'due_date' => $invoice->due_date->toDateString(),
                'tax_treatment' => $invoice->tax_treatment,
                'tax_percent' => (string) $invoice->tax_percent_snapshot,
                'is_tax_inclusive' => $invoice->is_tax_inclusive ? 'true' : 'false',
                'subtotal_gross' => (string) $invoice->subtotal_gross,
                'discount_total' => (string) $invoice->discount_total,
                'dpp_total' => (string) $invoice->dpp_total,
                'tax_total' => (string) $invoice->tax_total,
                'grand_total' => (string) $invoice->grand_total,
                'price_variance_total' => (string) $invoice->price_variance_total,
                'variance_reason' => $invoice->variance_reason ?? '',
                'paid_amount' => (string) $invoice->paid_amount,
                'remaining_amount' => $remaining,
                'notes' => $invoice->notes ?? '',
                'void_reason' => $invoice->void_reason ?? '',
            ];
        }

        return [
            'count' => $count,
            'headers' => $headers,
            'rows' => $rows,
            'text_columns' => [
                'invoice_number', 'supplier_code', 'supplier_name', 'purchase_order_number',
                'status', 'tax_treatment', 'variance_reason', 'notes', 'void_reason',
            ],
        ];
    }

    // ==========================================
    // SUPPLIER PAYMENTS
    // ==========================================

    /**
     * @param  array<string, mixed>  $filters
     */
    public function getPayments(int $outletId, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = SupplierPayment::query()
            ->where('outlet_id', $outletId)
            ->with(['invoice', 'supplier', 'outlet', 'createdBy', 'voidedBy']);

        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }
        if (! empty($filters['supplier_invoice_id'])) {
            $query->where('supplier_invoice_id', (int) $filters['supplier_invoice_id']);
        }
        if (! empty($filters['supplier_id'])) {
            $query->where('supplier_id', (int) $filters['supplier_id']);
        }
        if (! empty($filters['payment_method'])) {
            $query->where('payment_method', (string) $filters['payment_method']);
        }
        if (! empty($filters['search'])) {
            $pattern = $this->likePattern((string) $filters['search']);
            $query->where(function ($scope) use ($pattern): void {
                $scope->whereRaw("reference_number ILIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereHas('invoice', fn ($q) => $q->whereRaw("invoice_number ILIKE ? ESCAPE '!'", [$pattern]));
            });
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('payment_date', '>=', (string) $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('payment_date', '<=', (string) $filters['date_to']);
        }

        return $query->orderByDesc('payment_date')->orderByDesc('id')->paginate(max(1, $perPage));
    }

    public function findPayment(int $id, int $outletId): SupplierPayment
    {
        $payment = SupplierPayment::query()
            ->where('outlet_id', $outletId)
            ->whereKey($id)
            ->with(['invoice', 'supplier', 'outlet', 'createdBy', 'voidedBy'])
            ->first();

        if (! $payment instanceof SupplierPayment) {
            throw (new ModelNotFoundException)->setModel(SupplierPayment::class, [$id]);
        }

        return $payment;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{payment: SupplierPayment, invoice: SupplierInvoice, replayed: bool}
     */
    public function createPayment(int $invoiceId, int $outletId, array $data, string $idempotencyKey, User $actor): array
    {
        $this->assertManager($actor);
        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '' || mb_strlen($idempotencyKey) > 100) {
            throw ValidationException::withMessages([
                'idempotency_key' => ['The Idempotency-Key header must be 1-100 characters.'],
            ]);
        }

        $amount = BcMath::round((string) ($data['amount'] ?? '0'), 2);
        if (bccomp($amount, '0', 2) <= 0) {
            throw ValidationException::withMessages(['amount' => ['Payment amount must be greater than zero.']]);
        }
        $method = trim((string) ($data['payment_method'] ?? ''));
        if (! in_array($method, SupplierPayment::METHODS, true)) {
            throw ValidationException::withMessages(['payment_method' => ['The selected payment method is invalid.']]);
        }
        $rawDate = isset($data['payment_date']) && is_string($data['payment_date']) ? trim($data['payment_date']) : null;
        $reference = $this->nullableText($data['reference_number'] ?? null);
        $notes = $this->nullableText($data['notes'] ?? null);

        $fingerprint = RequestFingerprint::make([
            'invoice_id' => $invoiceId,
            'outlet_id' => $outletId,
            'amount' => $amount,
            'payment_method' => $method,
            'payment_date' => $rawDate,
            'reference_number' => $reference,
            'notes' => $notes,
            'actor_id' => $actor->id,
        ]);

        $probe = SupplierInvoice::query()->where('outlet_id', $outletId)->whereKey($invoiceId)->first();
        if (! $probe instanceof SupplierInvoice) {
            throw (new ModelNotFoundException)->setModel(SupplierInvoice::class, [$invoiceId]);
        }

        try {
            $result = DB::transaction(function () use ($invoiceId, $outletId, $amount, $method, $rawDate, $reference, $notes, $idempotencyKey, $fingerprint, $actor, $probe): array {
                $outlet = Outlet::query()->whereKey($outletId)->lockForUpdate()->first();
                if (! $outlet instanceof Outlet || ! $outlet->is_active) {
                    abort(409, 'outlet_inactive');
                }
                $po = PurchaseOrder::query()->whereKey($probe->purchase_order_id)->lockForUpdate()->firstOrFail();
                PurchaseOrderItem::query()
                    ->where('purchase_order_id', $po->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $invoice = SupplierInvoice::query()
                    ->where('outlet_id', $outletId)
                    ->whereKey($invoiceId)
                    ->lockForUpdate()
                    ->firstOrFail();

                $existing = SupplierPayment::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();
                if ($existing instanceof SupplierPayment) {
                    if ((int) $existing->supplier_invoice_id !== (int) $invoice->id || $existing->request_fingerprint !== $fingerprint) {
                        throw IdempotencyConflictException::keyReused();
                    }

                    return [
                        'payment' => $this->findPayment((int) $existing->id, $outletId),
                        'invoice' => $this->findInvoice((int) $invoice->id, $outletId),
                        'replayed' => true,
                    ];
                }

                if ($invoice->status === SupplierInvoice::STATUS_VOIDED) {
                    throw PurchasingConflictException::invalidStatus('Supplier invoice', $invoice->status, 'receive a payment');
                }

                $remaining = BcMath::round(
                    bcsub((string) $invoice->grand_total, (string) $invoice->paid_amount, BcMath::SCALE),
                    2
                );
                if (bccomp($amount, $remaining, 2) > 0) {
                    throw PurchasingConflictException::invoiceOverpayment($remaining, $amount);
                }

                $paymentDate = $this->resolveDate($rawDate, $outlet->timezone);
                $payment = SupplierPayment::query()->create([
                    'outlet_id' => $outletId,
                    'supplier_id' => (int) $invoice->supplier_id,
                    'supplier_invoice_id' => (int) $invoice->id,
                    'amount' => $amount,
                    'payment_method' => $method,
                    'payment_date' => $paymentDate,
                    'reference_number' => $reference,
                    'notes' => $notes,
                    'status' => SupplierPayment::STATUS_POSTED,
                    'idempotency_key' => $idempotencyKey,
                    'request_fingerprint' => $fingerprint,
                    'created_by' => $actor->id,
                    'version' => 1,
                ]);

                $newPaid = BcMath::round(bcadd((string) $invoice->paid_amount, $amount, BcMath::SCALE), 2);
                $newStatus = bccomp($newPaid, (string) $invoice->grand_total, 2) >= 0
                    ? SupplierInvoice::STATUS_PAID
                    : SupplierInvoice::STATUS_PARTIALLY_PAID;
                $invoice->update([
                    'paid_amount' => $newPaid,
                    'status' => $newStatus,
                    'version' => (int) $invoice->version + 1,
                ]);

                $this->purchasing->recordEvent(
                    $outletId,
                    PurchasingEvent::ENTITY_SUPPLIER_PAYMENT,
                    (int) $payment->id,
                    PurchasingEvent::EVENT_PAYMENT_RECORDED,
                    $actor,
                    [
                        'supplier_invoice_id' => (int) $invoice->id,
                        'amount' => $amount,
                        'payment_method' => $method,
                        'payment_date' => $paymentDate,
                        'reference_number' => $reference,
                        'idempotency_key' => $idempotencyKey,
                        'request_fingerprint' => $fingerprint,
                        'invoice_status' => $newStatus,
                        'version' => (int) $payment->version,
                    ],
                );

                return [
                    'payment' => $this->findPayment((int) $payment->id, $outletId),
                    'invoice' => $this->findInvoice((int) $invoice->id, $outletId),
                    'replayed' => false,
                ];
            });
        } catch (QueryException $exception) {
            if (($exception->errorInfo[0] ?? null) === '23505' && str_contains($exception->getMessage(), 'supplier_payments_idempotency_key_unique')) {
                throw IdempotencyConflictException::keyReused();
            }

            throw $exception;
        }

        return $result;
    }

    /**
     * @return array{payment: SupplierPayment, invoice: SupplierInvoice}
     */
    public function voidPayment(int $id, int $outletId, int $expectedVersion, string $reason, User $actor): array
    {
        $this->assertManager($actor);
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => ['A void reason of at least 3 characters is required.']]);
        }

        $probe = SupplierPayment::query()->where('outlet_id', $outletId)->whereKey($id)->first();
        if (! $probe instanceof SupplierPayment) {
            throw (new ModelNotFoundException)->setModel(SupplierPayment::class, [$id]);
        }
        $invoiceProbe = SupplierInvoice::query()->whereKey($probe->supplier_invoice_id)->first();
        if (! $invoiceProbe instanceof SupplierInvoice) {
            throw (new ModelNotFoundException)->setModel(SupplierInvoice::class, [(int) $probe->supplier_invoice_id]);
        }

        return DB::transaction(function () use ($id, $outletId, $expectedVersion, $reason, $actor, $invoiceProbe): array {
            $outlet = Outlet::query()->whereKey($outletId)->lockForUpdate()->first();
            if (! $outlet instanceof Outlet || ! $outlet->is_active) {
                abort(409, 'outlet_inactive');
            }
            $po = PurchaseOrder::query()->whereKey($invoiceProbe->purchase_order_id)->lockForUpdate()->firstOrFail();
            PurchaseOrderItem::query()
                ->where('purchase_order_id', $po->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $invoice = SupplierInvoice::query()
                ->where('outlet_id', $outletId)
                ->whereKey($invoiceProbe->id)
                ->lockForUpdate()
                ->firstOrFail();
            $payment = SupplierPayment::query()
                ->where('outlet_id', $outletId)
                ->whereKey($id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($payment->status !== SupplierPayment::STATUS_POSTED) {
                throw PurchasingConflictException::invalidStatus('Supplier payment', $payment->status, 'be voided');
            }
            if ((int) $payment->version !== $expectedVersion) {
                throw PurchasingConflictException::versionConflict('supplier payment', $expectedVersion, (int) $payment->version);
            }
            if ($invoice->status === SupplierInvoice::STATUS_VOIDED) {
                throw PurchasingConflictException::invalidStatus('Supplier invoice', $invoice->status, 'receive a payment adjustment');
            }

            $payment->update([
                'status' => SupplierPayment::STATUS_VOIDED,
                'void_reason' => $reason,
                'voided_by' => $actor->id,
                'voided_at' => now(),
                'version' => (int) $payment->version + 1,
            ]);

            $newPaid = BcMath::round(
                bcsub((string) $invoice->paid_amount, (string) $payment->amount, BcMath::SCALE),
                2
            );
            if (bccomp($newPaid, '0', 2) < 0) {
                $newPaid = '0.00';
            }
            if (bccomp($newPaid, '0', 2) === 0) {
                $newStatus = SupplierInvoice::STATUS_UNPAID;
            } elseif (bccomp($newPaid, (string) $invoice->grand_total, 2) >= 0) {
                $newStatus = SupplierInvoice::STATUS_PAID;
            } else {
                $newStatus = SupplierInvoice::STATUS_PARTIALLY_PAID;
            }
            $invoice->update([
                'paid_amount' => $newPaid,
                'status' => $newStatus,
                'version' => (int) $invoice->version + 1,
            ]);

            $this->purchasing->recordEvent(
                $outletId,
                PurchasingEvent::ENTITY_SUPPLIER_PAYMENT,
                (int) $payment->id,
                PurchasingEvent::EVENT_PAYMENT_VOIDED,
                $actor,
                [
                    'supplier_invoice_id' => (int) $invoice->id,
                    'amount' => (string) $payment->amount,
                    'reason' => $reason,
                    'invoice_status' => $newStatus,
                    'version' => (int) $payment->version,
                ],
            );

            return [
                'payment' => $this->findPayment((int) $payment->id, $outletId),
                'invoice' => $this->findInvoice((int) $invoice->id, $outletId),
            ];
        });
    }

    // ==========================================
    // AP AGING
    // ==========================================

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getApAging(int $outletId, array $filters = []): array
    {
        $outlet = Outlet::query()->findOrFail($outletId);
        $asOfDate = isset($filters['as_of_date']) && $filters['as_of_date'] !== ''
            ? (string) $filters['as_of_date']
            : CarbonImmutable::now($outlet->timezone)->format('Y-m-d');
        $asOf = CarbonImmutable::parse($asOfDate, $outlet->timezone)->startOfDay();

        $allRows = $this->apAgingRows($outletId, $asOf, $filters);
        $buckets = [];
        foreach (self::BUCKETS as $bucket) {
            $buckets[$bucket] = [
                'invoice_count' => 0,
                'remaining_amount' => '0.00',
            ];
        }
        $grandTotal = '0';
        $paidTotal = '0';
        $remainingTotal = '0';
        foreach ($allRows as $row) {
            $buckets[$row['bucket']]['invoice_count']++;
            $buckets[$row['bucket']]['remaining_amount'] = BcMath::round(
                bcadd($buckets[$row['bucket']]['remaining_amount'], $row['remaining_amount'], BcMath::SCALE),
                2
            );
            $grandTotal = bcadd($grandTotal, $row['grand_total'], BcMath::SCALE);
            $paidTotal = bcadd($paidTotal, $row['paid_amount'], BcMath::SCALE);
            $remainingTotal = bcadd($remainingTotal, $row['remaining_amount'], BcMath::SCALE);
        }

        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));
        $total = count($allRows);
        $data = array_slice($allRows, ($page - 1) * $perPage, $perPage);

        return [
            'as_of_date' => $asOf->format('Y-m-d'),
            'timezone' => $outlet->timezone,
            'buckets' => $buckets,
            'totals' => [
                'invoice_count' => $total,
                'grand_total' => BcMath::round($grandTotal, 2),
                'paid_amount' => BcMath::round($paidTotal, 2),
                'remaining_amount' => BcMath::round($remainingTotal, 2),
            ],
            'data' => $data,
            'meta' => [
                'current_page' => $page,
                'last_page' => $total === 0 ? 1 : (int) ceil($total / $perPage),
                'per_page' => $perPage,
                'total' => $total,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{count:int, headers:list<string>, rows:list<array<string,mixed>>, text_columns:list<string>}
     */
    public function exportApAging(int $outletId, array $filters = []): array
    {
        $outlet = Outlet::query()->findOrFail($outletId);
        $asOfDate = isset($filters['as_of_date']) && $filters['as_of_date'] !== ''
            ? (string) $filters['as_of_date']
            : CarbonImmutable::now($outlet->timezone)->format('Y-m-d');
        $rows = $this->apAgingRows(
            $outletId,
            CarbonImmutable::parse($asOfDate, $outlet->timezone)->startOfDay(),
            $filters,
        );
        $count = count($rows);
        if ($count > self::EXPORT_LIMIT) {
            return ['count' => $count, 'headers' => [], 'rows' => [], 'text_columns' => []];
        }

        $headers = [
            'invoice_id', 'invoice_number', 'supplier_code', 'supplier_name',
            'purchase_order_number', 'invoice_date', 'due_date', 'days_overdue', 'bucket',
            'status', 'grand_total', 'paid_amount', 'remaining_amount',
        ];
        $exportRows = array_map(static fn (array $row): array => [
            'invoice_id' => $row['invoice_id'],
            'invoice_number' => $row['invoice_number'],
            'supplier_code' => $row['supplier_code'],
            'supplier_name' => $row['supplier_name'],
            'purchase_order_number' => $row['purchase_order_number'],
            'invoice_date' => $row['invoice_date'],
            'due_date' => $row['due_date'],
            'days_overdue' => $row['days_overdue'],
            'bucket' => $row['bucket'],
            'status' => $row['status'],
            'grand_total' => $row['grand_total'],
            'paid_amount' => $row['paid_amount'],
            'remaining_amount' => $row['remaining_amount'],
        ], $rows);

        return [
            'count' => $count,
            'headers' => $headers,
            'rows' => $exportRows,
            'text_columns' => [
                'invoice_number', 'supplier_code', 'supplier_name', 'purchase_order_number', 'bucket', 'status',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private function apAgingRows(int $outletId, CarbonImmutable $asOf, array $filters): array
    {
        $query = SupplierInvoice::query()
            ->where('outlet_id', $outletId)
            ->whereIn('status', SupplierInvoice::OPEN_PAYABLE_STATUSES)
            ->with(['supplier', 'purchaseOrder']);

        if (! empty($filters['supplier_id'])) {
            $query->where('supplier_id', (int) $filters['supplier_id']);
        }
        if (! empty($filters['search'])) {
            $pattern = $this->likePattern((string) $filters['search']);
            $query->where(function ($scope) use ($pattern): void {
                $scope->whereRaw("invoice_number ILIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereHas('supplier', function ($supplier) use ($pattern): void {
                        $supplier->whereRaw("name ILIKE ? ESCAPE '!'", [$pattern])
                            ->orWhereRaw("code ILIKE ? ESCAPE '!'", [$pattern]);
                    });
            });
        }

        $invoices = $query->orderBy('due_date')->orderBy('id')->get();
        $rows = [];
        foreach ($invoices as $invoice) {
            $dueDate = CarbonImmutable::parse($invoice->due_date->toDateString(), $asOf->getTimezone())->startOfDay();
            $daysOverdue = 0;
            if ($dueDate->lessThan($asOf)) {
                $daysOverdue = (int) $dueDate->diffInDays($asOf);
            }
            $bucket = match (true) {
                $daysOverdue <= 0 => self::BUCKET_NOT_DUE,
                $daysOverdue <= 7 => self::BUCKET_1_7,
                $daysOverdue <= 30 => self::BUCKET_8_30,
                $daysOverdue <= 60 => self::BUCKET_31_60,
                default => self::BUCKET_61_PLUS,
            };
            $remaining = BcMath::round(
                bcsub((string) $invoice->grand_total, (string) $invoice->paid_amount, BcMath::SCALE),
                2
            );
            if (bccomp($remaining, '0', 2) < 0) {
                $remaining = '0.00';
            }

            $rows[] = [
                'invoice_id' => (int) $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'supplier_id' => (int) $invoice->supplier_id,
                'supplier_code' => $invoice->supplier->code,
                'supplier_name' => $invoice->supplier->name,
                'purchase_order_id' => (int) $invoice->purchase_order_id,
                'purchase_order_number' => $invoice->purchaseOrder->po_number,
                'invoice_date' => $invoice->invoice_date->toDateString(),
                'due_date' => $invoice->due_date->toDateString(),
                'days_overdue' => $daysOverdue,
                'bucket' => $bucket,
                'status' => $invoice->status,
                'grand_total' => (string) $invoice->grand_total,
                'paid_amount' => (string) $invoice->paid_amount,
                'remaining_amount' => $remaining,
            ];
        }

        return $rows;
    }

    // ==========================================
    // HELPERS
    // ==========================================

    private function assertManager(User $actor): void
    {
        if (! in_array($actor->role, [Role::Admin, Role::Manager], true)) {
            throw new AccessDeniedHttpException('Only admin or manager may manage supplier invoices and payments.');
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<SupplierInvoice>
     */
    private function invoiceFilterQuery(int $outletId, array $filters): Builder
    {
        $query = SupplierInvoice::query()->where('outlet_id', $outletId);
        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }
        if (! empty($filters['supplier_id'])) {
            $query->where('supplier_id', (int) $filters['supplier_id']);
        }
        if (! empty($filters['purchase_order_id'])) {
            $query->where('purchase_order_id', (int) $filters['purchase_order_id']);
        }
        if (! empty($filters['search'])) {
            $pattern = $this->likePattern((string) $filters['search']);
            $query->where('invoice_number', 'ILIKE', $pattern);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('invoice_date', '>=', (string) $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('invoice_date', '<=', (string) $filters['date_to']);
        }

        return $query;
    }

    /**
     * @return array<int|string, mixed>
     */
    private function invoiceRelations(): array
    {
        return [
            'outlet',
            'supplier',
            'purchaseOrder',
            'items.rawMaterial',
            'events',
            'createdBy',
            'voidedBy',
        ];
    }

    private function normalizeInvoiceNumber(string $value): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($value));

        return mb_strtoupper(is_string($collapsed) ? $collapsed : trim($value));
    }

    private function likePattern(string $search): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($search)).'%';
    }

    private function resolveDate(mixed $value, string $timezone): string
    {
        $tz = $timezone !== '' ? $timezone : 'UTC';
        if (is_string($value) && trim($value) !== '') {
            return CarbonImmutable::parse(trim($value), $tz)->format('Y-m-d');
        }

        return CarbonImmutable::now($tz)->format('Y-m-d');
    }

    private function roundQty(string $value): string
    {
        return BcMath::round(BcMath::normalize($value), 4);
    }

    private function nullableText(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
