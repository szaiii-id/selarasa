<?php

declare(strict_types=1);

namespace App\Services\Printing;

use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\PrintingConflictException;
use App\Models\CashierShift;
use App\Models\CashierShiftReconciliation;
use App\Models\OpenBill;
use App\Models\OpenBillItem;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\OutletDiningSetting;
use App\Models\OutletPrinter;
use App\Models\OutletReconciliationSetting;
use App\Models\PrintJob;
use App\Models\PrintJobEvent;
use App\Models\PrintStationRoute;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\Dining\OpenBillService;
use App\Services\Shift\ShiftReconciliationService;
use App\Services\Shift\SupervisorPinVerifier;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * Thermal printing orchestration (PRD-SR-PRT-001):
 * - outlet printer & station route configuration
 * - server-side document assembly + ESC/POS rendering snapshot
 * - idempotent POS job creation, result reporting, reprint and drawer pulse
 */
final class PrintJobService
{
    public function __construct(
        private readonly PrintDocumentBuilder $builder,
        private readonly OpenBillService $openBills,
        private readonly ShiftReconciliationService $reconciliation,
        private readonly SupervisorPinVerifier $supervisorPins,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginateJobs(int $outletId, array $filters = [], int $perPage = 20): LengthAwarePaginator
    {
        $query = PrintJob::query()
            ->where('outlet_id', $outletId)
            ->with('printer')
            ->orderByDesc('id');

        $documentType = $filters['document_type'] ?? null;

        if (is_string($documentType) && in_array($documentType, PrintJob::DOCUMENT_TYPES, true)) {
            $query->where('document_type', $documentType);
        }

        $status = $filters['status'] ?? null;

        if (is_string($status) && in_array($status, PrintJob::STATUSES, true)) {
            $query->where('status', $status);
        }

        $referenceType = $filters['reference_type'] ?? null;

        if (is_string($referenceType) && $referenceType !== '') {
            $query->where('reference_type', $referenceType);
        }

        $referenceId = $filters['reference_id'] ?? null;

        if (is_numeric($referenceId)) {
            $query->where('reference_id', (int) $referenceId);
        }

        return $query->paginate(max(1, min(100, $perPage)));
    }

    public function findJob(int $outletId, int $jobId): PrintJob
    {
        return PrintJob::query()
            ->where('outlet_id', $outletId)
            ->with(['printer', 'events'])
            ->findOrFail($jobId);
    }

    /**
     * @return EloquentCollection<int, OutletPrinter>
     */
    public function printersForOutlet(int $outletId, bool $includeInactive = false): EloquentCollection
    {
        $query = OutletPrinter::query()
            ->where('outlet_id', $outletId)
            ->orderBy('name');

        if (! $includeInactive) {
            $query->where('is_active', true);
        }

        return $query->get();
    }

    /**
     * @return EloquentCollection<int, PrintStationRoute>
     */
    public function routesForOutlet(int $outletId, bool $includeInactive = false): EloquentCollection
    {
        $query = PrintStationRoute::query()
            ->where('outlet_id', $outletId)
            ->with(['printer', 'productCategory'])
            ->orderBy('document_type')
            ->orderBy('station_key')
            ->orderBy('id');

        if (! $includeInactive) {
            $query->where('is_active', true)
                ->whereHas('printer', fn ($q) => $q->where('is_active', true));
        }

        return $query->get();
    }

    public function requirePinForReprint(int $outletId): bool
    {
        return (bool) $this->diningSettings($outletId)->require_pin_for_reprint;
    }

    public function isBlindCloseEnabled(int $outletId): bool
    {
        $setting = OutletReconciliationSetting::query()->firstOrCreate(
            ['outlet_id' => $outletId],
            [
                'cash_out_approval_threshold' => '100000.00',
                'variance_note_threshold' => '0.00',
                'blind_close_enabled' => true,
                'enforce_cash_out_balance_guard' => true,
                'version' => 0,
            ],
        );

        return (bool) $setting->blind_close_enabled;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createPrinter(int $outletId, array $data, User $actor): OutletPrinter
    {
        $this->assertOutletActive($outletId);
        $attributes = $this->normalizePrinterData($data, null);
        $this->assertPrinterNameUnique($outletId, $attributes['name']);

        return OutletPrinter::query()->create([
            ...$attributes,
            'outlet_id' => $outletId,
            'version' => 1,
            'updated_by' => $actor->id,
        ])->fresh();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updatePrinter(OutletPrinter $printer, array $data, User $actor): OutletPrinter
    {
        $this->assertOutletActive((int) $printer->outlet_id);

        return DB::transaction(function () use ($printer, $data, $actor): OutletPrinter {
            $locked = OutletPrinter::query()->whereKey($printer->id)->lockForUpdate()->firstOrFail();
            $expected = $this->intValue($data, 'expected_version', (int) $locked->version);

            if ($expected !== (int) $locked->version) {
                throw PrintingConflictException::versionConflict($expected, (int) $locked->version, 'printer');
            }

            $attributes = $this->normalizePrinterData($data, $locked);
            $this->assertPrinterNameUnique((int) $locked->outlet_id, $attributes['name'], (int) $locked->id);

            $locked->update([
                ...$attributes,
                'version' => (int) $locked->version + 1,
                'updated_by' => $actor->id,
            ]);

            return $locked->fresh();
        });
    }

    public function deletePrinter(OutletPrinter $printer, int $expectedVersion): void
    {
        $this->assertOutletActive((int) $printer->outlet_id);

        DB::transaction(function () use ($printer, $expectedVersion): void {
            $locked = OutletPrinter::query()->whereKey($printer->id)->lockForUpdate()->firstOrFail();

            if ($expectedVersion !== (int) $locked->version) {
                throw PrintingConflictException::versionConflict($expectedVersion, (int) $locked->version, 'printer');
            }

            if (PrintStationRoute::query()->where('printer_id', $locked->id)->exists()) {
                throw PrintingConflictException::printerInUse();
            }

            $locked->delete();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createRoute(int $outletId, array $data, User $actor): PrintStationRoute
    {
        $this->assertOutletActive($outletId);
        $attributes = $this->normalizeRouteData($data, null, $outletId);
        $this->assertRouteUnique($outletId, $attributes);

        return PrintStationRoute::query()->create([
            ...$attributes,
            'outlet_id' => $outletId,
            'version' => 1,
            'updated_by' => $actor->id,
        ])->load(['printer', 'productCategory']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateRoute(PrintStationRoute $route, array $data, User $actor): PrintStationRoute
    {
        $this->assertOutletActive((int) $route->outlet_id);

        return DB::transaction(function () use ($route, $data, $actor): PrintStationRoute {
            $locked = PrintStationRoute::query()->whereKey($route->id)->lockForUpdate()->firstOrFail();
            $expected = $this->intValue($data, 'expected_version', (int) $locked->version);

            if ($expected !== (int) $locked->version) {
                throw PrintingConflictException::versionConflict($expected, (int) $locked->version, 'station route');
            }

            $attributes = $this->normalizeRouteData($data, $locked, (int) $locked->outlet_id);
            $this->assertRouteUnique((int) $locked->outlet_id, $attributes, (int) $locked->id);

            $locked->update([
                ...$attributes,
                'version' => (int) $locked->version + 1,
                'updated_by' => $actor->id,
            ]);

            return $locked->fresh()->load(['printer', 'productCategory']);
        });
    }

    public function deleteRoute(PrintStationRoute $route, int $expectedVersion): void
    {
        $this->assertOutletActive((int) $route->outlet_id);

        DB::transaction(function () use ($route, $expectedVersion): void {
            $locked = PrintStationRoute::query()->whereKey($route->id)->lockForUpdate()->firstOrFail();

            if ($expectedVersion !== (int) $locked->version) {
                throw PrintingConflictException::versionConflict($expectedVersion, (int) $locked->version, 'station route');
            }

            $locked->delete();
        });
    }

    public function testPrint(OutletPrinter $printer, User $actor): PrintJob
    {
        $outlet = Outlet::query()->findOrFail((int) $printer->outlet_id);
        $this->assertOutletActive((int) $outlet->id);

        $document = $this->builder->testPrint([
            'chars_per_line' => (int) $printer->chars_per_line,
            'outlet' => $this->outletContext($outlet),
            'printer_name' => $printer->name,
            'connection_label' => $this->connectionLabel($printer),
            'datetime' => $this->localTime($outlet, now()),
        ]);

        return $this->persistJob(
            outlet: $outlet,
            actor: $actor,
            documentType: PrintJob::TYPE_TEST_PRINT,
            document: $document,
            printer: $printer,
            stationKey: 'test',
            stationName: $printer->name,
            referenceType: null,
            referenceId: null,
            referenceNumber: null,
            batchId: (string) Str::uuid(),
            isReprint: false,
            copyNumber: 1,
            reason: null,
            approvedBy: null,
            sourceJobId: null,
            eventType: PrintJobEvent::EVENT_TEST_PRINTED,
        );
    }

    /**
     * @return EloquentCollection<int, PrintJob>
     */
    public function createPosJobs(
        CashierShift $shift,
        User $actor,
        array $data,
        ?string $idempotencyKey = null,
    ): EloquentCollection {
        $outlet = Outlet::query()->findOrFail((int) $shift->outlet_id);
        $this->assertOutletActive((int) $outlet->id);

        $documentType = (string) ($data['document_type'] ?? '');

        if (! in_array($documentType, [
            PrintJob::TYPE_RECEIPT,
            PrintJob::TYPE_KOT,
            PrintJob::TYPE_PROFORMA,
            PrintJob::TYPE_VOID,
            PrintJob::TYPE_SHIFT_REPORT,
        ], true)) {
            throw ValidationException::withMessages([
                'document_type' => ['The selected document type is invalid.'],
            ]);
        }

        if ($idempotencyKey !== null) {
            $existing = PrintJob::query()
                ->where('outlet_id', $outlet->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing !== null) {
                $expectedReference = $this->expectedReference($documentType, $data);
                $roundMismatch = $documentType === PrintJob::TYPE_KOT
                    && isset($data['round_no'])
                    && is_numeric($data['round_no'])
                    && (int) ($existing->payload['round_no'] ?? 0) !== (int) $data['round_no'];

                if ($existing->document_type !== $documentType
                    || $roundMismatch
                    || $existing->reference_type !== $expectedReference['type']
                    || (int) $existing->reference_id !== (int) $expectedReference['id']
                ) {
                    throw IdempotencyConflictException::keyReused();
                }

                return PrintJob::query()
                    ->where('outlet_id', $outlet->id)
                    ->where('batch_id', $existing->batch_id)
                    ->with(['printer', 'events'])
                    ->orderBy('id')
                    ->get();
            }
        }

        return DB::transaction(function () use ($shift, $actor, $outlet, $data, $documentType, $idempotencyKey): EloquentCollection {
            $batchId = (string) Str::uuid();

            $jobs = match ($documentType) {
                PrintJob::TYPE_RECEIPT => $this->receiptJobs($outlet, $shift, $actor, $data, $batchId, $idempotencyKey),
                PrintJob::TYPE_KOT => $this->kotJobs($outlet, $shift, $actor, $data, $batchId, $idempotencyKey),
                PrintJob::TYPE_PROFORMA => $this->proformaJobs($outlet, $shift, $actor, $data, $batchId, $idempotencyKey),
                PrintJob::TYPE_VOID => $this->voidJobs($outlet, $shift, $actor, $data, $batchId, $idempotencyKey),
                PrintJob::TYPE_SHIFT_REPORT => $this->shiftReportJobs($outlet, $shift, $actor, $data, $batchId, $idempotencyKey),
            };

            return new EloquentCollection(array_map(
                static fn (PrintJob $job): PrintJob => $job->load(['printer', 'events']),
                $jobs,
            ));
        });
    }

    public function recordResult(
        PrintJob $job,
        string $status,
        ?string $errorCode,
        ?string $errorMessage,
        User $actor,
    ): PrintJob {
        if (! in_array($status, [PrintJob::STATUS_PRINTED, PrintJob::STATUS_FAILED], true)) {
            throw ValidationException::withMessages([
                'status' => ['The status must be printed or failed.'],
            ]);
        }

        return DB::transaction(function () use ($job, $status, $errorCode, $errorMessage, $actor): PrintJob {
            $locked = PrintJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === $status) {
                return $locked->fresh()->load(['printer', 'events']);
            }

            if ($locked->status === PrintJob::STATUS_PRINTED) {
                throw PrintingConflictException::invalidState('A printed job cannot change status.');
            }

            $attrs = [
                'status' => $status,
                'attempts' => (int) $locked->attempts + 1,
                'error_code' => $status === PrintJob::STATUS_FAILED ? $this->truncate($errorCode, 64) : null,
                'error_message' => $status === PrintJob::STATUS_FAILED ? $this->truncate($errorMessage, 255) : null,
            ];

            if ($status === PrintJob::STATUS_PRINTED) {
                $attrs['printed_at'] = now();
            }

            $locked->update($attrs);

            PrintJobEvent::query()->create([
                'print_job_id' => $locked->id,
                'event_type' => $status === PrintJob::STATUS_PRINTED ? PrintJobEvent::EVENT_PRINTED : PrintJobEvent::EVENT_FAILED,
                'actor_id' => $actor->id,
                'payload' => [
                    'error_code' => $attrs['error_code'],
                    'error_message' => $attrs['error_message'],
                    'attempts' => $attrs['attempts'],
                ],
            ]);

            return $locked->fresh()->load(['printer', 'events']);
        });
    }

    public function reprint(
        PrintJob $job,
        int $outletId,
        User $actor,
        string $reason,
        ?string $approvalUsername = null,
        ?string $approvalPin = null,
        bool $fromPos = false,
    ): PrintJob {
        $reason = trim($reason);

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 255) {
            throw ValidationException::withMessages(['reason' => ['The reason must be between 5 and 255 characters.']]);
        }

        if (! in_array($job->document_type, [
            PrintJob::TYPE_RECEIPT,
            PrintJob::TYPE_KOT,
            PrintJob::TYPE_PROFORMA,
            PrintJob::TYPE_VOID,
            PrintJob::TYPE_SHIFT_REPORT,
        ], true)) {
            throw ValidationException::withMessages(['document_type' => ['This job type cannot be reprinted.']]);
        }

        $outlet = Outlet::query()->findOrFail($outletId);
        $this->assertOutletActive($outletId);
        $approvedBy = null;

        if ($fromPos && $actor->roleValue() === 'cashier' && $this->requirePinForReprint($outletId)) {
            $approvedBy = $this->supervisorPins->verify($approvalUsername, $approvalPin, $outletId)->id;
        }

        $root = $this->reprintRoot($job);
        $copyNumber = $this->nextReprintCopy($root);
        $printer = $job->printer_id !== null
            ? OutletPrinter::query()->find($job->printer_id)
            : null;

        $document = $this->documentFromPayload($job->payload);
        $document['chars_per_line'] = $printer->chars_per_line ?? (int) $job->chars_per_line;

        return DB::transaction(function () use ($job, $outlet, $actor, $reason, $approvedBy, $root, $copyNumber, $printer, $document): PrintJob {
            $newJob = $this->persistJob(
                outlet: $outlet,
                actor: $actor,
                documentType: $job->document_type,
                document: $document,
                printer: $printer,
                stationKey: (string) $job->station_key,
                stationName: $job->station_name_snapshot,
                referenceType: $job->reference_type,
                referenceId: $job->reference_id === null ? null : (int) $job->reference_id,
                referenceNumber: $job->reference_number,
                batchId: (string) Str::uuid(),
                isReprint: true,
                copyNumber: $copyNumber,
                reason: $reason,
                approvedBy: $approvedBy,
                sourceJobId: $root->id,
                eventType: PrintJobEvent::EVENT_REPRINTED,
                idempotencyKey: null,
                charsOverride: (int) $document['chars_per_line'],
            );

            return $newJob->fresh()->load(['printer', 'events']);
        });
    }

    public function openDrawer(
        int $outletId,
        ?PrintJob $source,
        User $actor,
        string $reason,
        ?string $approvalUsername = null,
        ?string $approvalPin = null,
        bool $fromPos = false,
    ): PrintJob {
        $reason = trim($reason);

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 255) {
            throw ValidationException::withMessages(['reason' => ['The reason must be between 5 and 255 characters.']]);
        }

        $outlet = Outlet::query()->findOrFail($outletId);
        $this->assertOutletActive($outletId);
        $approvedBy = null;

        if ($fromPos && $actor->roleValue() === 'cashier') {
            $approvedBy = $this->supervisorPins->verify($approvalUsername, $approvalPin, $outletId)->id;
        }

        $route = $this->findRoute($outletId, PrintStationRoute::DOCUMENT_RECEIPT);
        $sourcePrinter = $source !== null && $source->printer_id !== null
            ? OutletPrinter::query()->find($source->printer_id)
            : null;
        $printer = $sourcePrinter ?? $route?->printer;

        if ($printer !== null && ! $printer->supports_cash_drawer) {
            throw ValidationException::withMessages([
                'printer_id' => ['Printer tidak mendukung pembuka laci kas.'],
            ]);
        }

        $document = $this->builder->openDrawer([
            'chars_per_line' => $printer->chars_per_line ?? 32,
            'outlet' => $this->outletContext($outlet),
            'datetime' => $this->localTime($outlet, now()),
            'username' => (string) $actor->username,
            'reason' => $reason,
        ]);

        return DB::transaction(function () use ($outlet, $source, $actor, $reason, $approvedBy, $route, $printer, $document): PrintJob {
            $newJob = $this->persistJob(
                outlet: $outlet,
                actor: $actor,
                documentType: PrintJob::TYPE_OPEN_DRAWER,
                document: $document,
                printer: $printer,
                stationKey: $route->station_key ?? 'cashier',
                stationName: $route->name ?? 'Kasir',
                referenceType: $source !== null ? 'print_job' : null,
                referenceId: $source?->id,
                referenceNumber: $source?->reference_number,
                batchId: (string) Str::uuid(),
                isReprint: false,
                copyNumber: 1,
                reason: $reason,
                approvedBy: $approvedBy,
                sourceJobId: null,
                eventType: PrintJobEvent::EVENT_DRAWER_OPENED,
            );

            return $newJob->load(['printer', 'events']);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<PrintJob>
     */
    private function receiptJobs(
        Outlet $outlet,
        CashierShift $shift,
        User $actor,
        array $data,
        string $batchId,
        ?string $idempotencyKey,
    ): array {
        $order = Order::query()
            ->where('outlet_id', $outlet->id)
            ->with(['items.modifiers', 'payments', 'openBill.diningTable'])
            ->findOrFail($this->requiredInt($data, 'order_id'));

        if ((int) $order->cashier_shift_id !== (int) $shift->id
            && $order->status !== Order::STATUS_COMPLETED) {
            throw ValidationException::withMessages(['order_id' => ['The order is not part of this shift.']]);
        }

        $payments = $order->payments->map(fn ($payment): array => [
            'payment_method' => (string) $payment->payment_method,
            'amount' => (string) $payment->amount,
            'cash_received' => $payment->cash_received === null ? null : (string) $payment->cash_received,
            'change_amount' => (string) $payment->change_amount,
            'reference_number' => $payment->reference_number,
            'external_payment_id' => $payment->external_payment_id,
            'issuer_label' => $payment->issuer_label,
            'card_last4' => $payment->card_last4,
        ])->all();

        $hasCash = $order->payments->contains(
            fn ($payment): bool => $payment->payment_method === 'cash'
                && $payment->status !== 'voided'
                && bccomp((string) $payment->amount, '0', 2) > 0
        );

        $items = $order->items->map(fn ($item): array => [
            'product_name' => (string) $item->product_name_snapshot,
            'variant_name' => (string) $item->variant_name_snapshot,
            'quantity' => (int) $item->quantity,
            'line_subtotal' => (string) $item->line_subtotal,
            'modifiers' => $item->modifiers->map(fn ($modifier): string => (string) $modifier->option_name_snapshot)->all(),
            'notes' => $item->notes === null || $item->notes === '' ? [] : [(string) $item->notes],
        ])->all();

        $totalPaid = '0';

        foreach ($order->payments as $payment) {
            if ($payment->status === 'voided') {
                continue;
            }
            $totalPaid = bcadd($totalPaid, (string) $payment->amount, 2);
        }

        if (bccomp($totalPaid, '0', 2) === 0) {
            $totalPaid = (string) $order->grand_total;
        }
        $document = $this->builder->receipt([
            'chars_per_line' => 32,
            'outlet' => $this->outletContext($outlet),
            'order' => [
                'order_number' => $order->order_number,
                'datetime' => $this->localTime($outlet, $order->completed_at),
                'cashier' => $actor->username,
                'channel_name' => $order->channel_name_snapshot,
                'table_label' => $order->openBill?->diningTable?->name,
                'equal_split' => $this->equalSplitForOrder($order),
                'items' => $items,
                'payments' => $payments,
                'subtotal_amount' => (string) $order->subtotal_amount,
                'service_charge_amount' => (string) $order->service_charge_amount,
                'tax_amount' => (string) $order->tax_amount,
                'tax_inclusive' => (bool) $order->tax_inclusive_snapshot,
                'rounding_amount' => (string) $order->rounding_amount,
                'grand_total' => (string) $order->grand_total,
                'total_paid' => $totalPaid,
                'customer_note' => $order->customer_note,
            ],
            'cash_payment' => $hasCash,
        ]);

        $route = $this->findRoute((int) $outlet->id, PrintStationRoute::DOCUMENT_RECEIPT);

        return [$this->persistJob(
            outlet: $outlet,
            actor: $actor,
            documentType: PrintJob::TYPE_RECEIPT,
            document: $document,
            printer: $route?->printer,
            stationKey: $route->station_key ?? 'cashier',
            stationName: $route->name ?? 'Kasir',
            referenceType: 'order',
            referenceId: (int) $order->id,
            referenceNumber: $order->order_number,
            batchId: $batchId,
            isReprint: false,
            copyNumber: 1,
            reason: null,
            approvedBy: null,
            sourceJobId: null,
            eventType: PrintJobEvent::EVENT_CREATED,
            idempotencyKey: $idempotencyKey,
        )];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<PrintJob>
     */
    private function kotJobs(
        Outlet $outlet,
        CashierShift $shift,
        User $actor,
        array $data,
        string $batchId,
        ?string $idempotencyKey,
    ): array {
        $bill = OpenBill::query()
            ->where('outlet_id', $outlet->id)
            ->with(['diningTable', 'items.modifiers', 'items.variant.product'])
            ->findOrFail($this->requiredInt($data, 'open_bill_id'));

        $roundNo = isset($data['round_no']) && is_numeric($data['round_no'])
            ? (int) $data['round_no']
            : (int) $bill->current_round_no;

        $items = $bill->items
            ->filter(fn (OpenBillItem $item): bool => $item->status === OpenBillItem::STATUS_FIRED
                && (int) $item->round_no === $roundNo)
            ->values();

        if ($items->isEmpty()) {
            throw ValidationException::withMessages([
                'round_no' => ['No fired items exist for this round.'],
            ]);
        }

        $routes = PrintStationRoute::query()
            ->where('outlet_id', $outlet->id)
            ->where('document_type', PrintStationRoute::DOCUMENT_KOT)
            ->where('is_active', true)
            ->whereHas('printer', fn ($q) => $q->where('is_active', true))
            ->with('printer')
            ->orderBy('id')
            ->get();

        $defaultRoute = $routes->firstWhere('product_category_id', null);
        $categoryRoutes = $routes->whereNotNull('product_category_id')->keyBy('product_category_id');
        $groups = [];

        foreach ($items as $item) {
            $variant = $item->variant;
            $categoryId = $variant?->product?->category_id;
            $route = $categoryId !== null
                ? ($categoryRoutes->get((int) $categoryId) ?? $defaultRoute)
                : $defaultRoute;
            $key = $route !== null ? 'route:'.$route->id : 'unrouted';

            if (! isset($groups[$key])) {
                $groups[$key] = ['route' => $route, 'items' => []];
            }

            $groups[$key]['items'][] = $item;
        }

        ksort($groups);
        $equalSplit = $bill->equal_split_parent_bill_id !== null && $bill->equal_split_index !== null
            ? ['index' => (int) $bill->equal_split_index, 'count' => (int) $bill->equal_split_count]
            : null;

        $jobs = [];
        $first = true;

        foreach ($groups as $group) {
            /** @var PrintStationRoute|null $route */
            $route = $group['route'];
            /** @var list<OpenBillItem> $groupItems */
            $groupItems = $group['items'];

            $document = $this->builder->kot([
                'chars_per_line' => $route->printer->chars_per_line ?? 32,
                'station_name' => $route->name ?? 'Dapur',
                'bill_number' => $bill->bill_number,
                'table_label' => $bill->diningTable?->name,
                'round_no' => $roundNo,
                'datetime' => $this->localTime($outlet, now()),
                'cashier_username' => $actor->username,
                'channel_name' => $bill->channel_name_snapshot,
                'equal_split' => $equalSplit,
                'items' => array_map(fn (OpenBillItem $item): array => [
                    'product_name' => (string) $item->product_name_snapshot,
                    'variant_name' => (string) $item->variant_name_snapshot,
                    'quantity' => (int) $item->quantity,
                    'modifiers' => $item->modifiers->map(fn ($modifier): string => (string) $modifier->option_name_snapshot)->all(),
                    'notes' => $item->notes,
                ], $groupItems),
            ]);

            $jobs[] = $this->persistJob(
                outlet: $outlet,
                actor: $actor,
                documentType: PrintJob::TYPE_KOT,
                document: $document,
                printer: $route?->printer,
                stationKey: $route->station_key ?? 'kitchen',
                stationName: $route->name ?? 'Dapur',
                referenceType: 'open_bill',
                referenceId: (int) $bill->id,
                referenceNumber: $bill->bill_number,
                batchId: $batchId,
                isReprint: false,
                copyNumber: 1,
                reason: null,
                approvedBy: null,
                sourceJobId: null,
                eventType: PrintJobEvent::EVENT_CREATED,
                idempotencyKey: $first ? $idempotencyKey : null,
            );

            $first = false;
        }

        return $jobs;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<PrintJob>
     */
    private function proformaJobs(
        Outlet $outlet,
        CashierShift $shift,
        User $actor,
        array $data,
        string $batchId,
        ?string $idempotencyKey,
    ): array {
        $bill = OpenBill::query()
            ->where('outlet_id', $outlet->id)
            ->with(['diningTable', 'items.modifiers'])
            ->findOrFail($this->requiredInt($data, 'open_bill_id'));

        $pricing = $this->openBills->quote($bill, (int) $outlet->id);
        $fired = $bill->items->where('status', OpenBillItem::STATUS_FIRED)->values();

        $document = $this->builder->proforma([
            'chars_per_line' => 32,
            'outlet' => $this->outletContext($outlet),
            'bill' => [
                'bill_number' => $bill->bill_number,
                'table_label' => $bill->diningTable?->name,
                'channel_name' => $bill->channel_name_snapshot,
                'opened_at' => $this->localTime($outlet, $bill->opened_at),
                'cashier_username' => $actor->username,
                'guest_label' => $bill->guest_label,
                'equal_split' => $bill->equal_split_parent_bill_id !== null && $bill->equal_split_index !== null
                    ? ['index' => (int) $bill->equal_split_index, 'count' => (int) $bill->equal_split_count]
                    : null,
                'items' => $fired->map(fn (OpenBillItem $item): array => [
                    'product_name' => (string) $item->product_name_snapshot,
                    'variant_name' => (string) $item->variant_name_snapshot,
                    'quantity' => (int) $item->quantity,
                    'line_subtotal' => (string) $item->line_subtotal_snapshot,
                    'modifiers' => $item->modifiers->map(fn ($modifier): string => (string) $modifier->option_name_snapshot)->all(),
                    'notes' => $item->notes === null || $item->notes === '' ? [] : [(string) $item->notes],
                ])->all(),
                'subtotal_amount' => $pricing->subtotalAmount,
                'grand_total' => $pricing->grandTotal,
            ],
        ]);

        $route = $this->findRoute((int) $outlet->id, PrintStationRoute::DOCUMENT_PROFORMA, PrintStationRoute::DOCUMENT_RECEIPT);

        return [$this->persistJob(
            outlet: $outlet,
            actor: $actor,
            documentType: PrintJob::TYPE_PROFORMA,
            document: $document,
            printer: $route?->printer,
            stationKey: $route->station_key ?? 'cashier',
            stationName: $route->name ?? 'Kasir',
            referenceType: 'open_bill',
            referenceId: (int) $bill->id,
            referenceNumber: $bill->bill_number,
            batchId: $batchId,
            isReprint: false,
            copyNumber: 1,
            reason: null,
            approvedBy: null,
            sourceJobId: null,
            eventType: PrintJobEvent::EVENT_CREATED,
            idempotencyKey: $idempotencyKey,
        )];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<PrintJob>
     */
    private function voidJobs(
        Outlet $outlet,
        CashierShift $shift,
        User $actor,
        array $data,
        string $batchId,
        ?string $idempotencyKey,
    ): array {
        $referenceType = 'order';
        $referenceId = null;
        $referenceNumber = null;
        $orderContext = [];
        $items = [];

        if (isset($data['order_id']) && is_numeric($data['order_id'])) {
            $order = Order::query()
                ->where('outlet_id', $outlet->id)
                ->with(['items.modifiers'])
                ->findOrFail((int) $data['order_id']);

            $referenceId = (int) $order->id;
            $referenceNumber = $order->order_number;
            $items = $order->items->map(fn ($item): array => [
                'product_name' => (string) $item->product_name_snapshot,
                'variant_name' => (string) $item->variant_name_snapshot,
                'quantity' => (int) $item->quantity,
                'line_subtotal' => (string) $item->line_subtotal,
                'modifiers' => $item->modifiers->map(fn ($modifier): string => (string) $modifier->option_name_snapshot)->all(),
                'notes' => $item->notes === null || $item->notes === '' ? [] : [(string) $item->notes],
            ])->all();

            $orderContext = [
                'order_number' => $order->order_number,
                'voided_at' => $this->localTime($outlet, $order->voided_at ?? now()),
                'voided_by' => $this->username($order->voided_by, $actor),
                'void_reason' => $order->void_reason ?? '-',
                'channel_name' => $order->channel_name_snapshot,
                'void_total' => (string) $order->grand_total,
                'items' => $items,
            ];
        } elseif (isset($data['open_bill_item_id']) && is_numeric($data['open_bill_item_id'])) {
            $item = OpenBillItem::query()
                ->whereKey((int) $data['open_bill_item_id'])
                ->whereHas('openBill', fn ($q) => $q->where('outlet_id', $outlet->id))
                ->with(['openBill', 'modifiers'])
                ->firstOrFail();

            $bill = $item->openBill;
            $referenceType = 'open_bill_item';
            $referenceId = (int) $item->id;
            $referenceNumber = $bill?->bill_number;
            $orderContext = [
                'order_number' => $bill->bill_number ?? '-',
                'voided_at' => $this->localTime($outlet, $item->voided_at ?? now()),
                'voided_by' => $this->username($item->voided_by_user_id, $actor),
                'void_reason' => $item->void_reason ?? '-',
                'channel_name' => $bill->channel_name_snapshot ?? '-',
                'void_total' => (string) $item->line_subtotal_snapshot,
                'items' => [[
                    'product_name' => (string) $item->product_name_snapshot,
                    'variant_name' => (string) $item->variant_name_snapshot,
                    'quantity' => (int) $item->quantity,
                    'line_subtotal' => (string) $item->line_subtotal_snapshot,
                    'modifiers' => $item->modifiers->map(fn ($modifier): string => (string) $modifier->option_name_snapshot)->all(),
                    'notes' => $item->notes === null || $item->notes === '' ? [] : [(string) $item->notes],
                ]],
            ];
        } else {
            throw ValidationException::withMessages([
                'order_id' => ['An order_id or open_bill_item_id is required for a void receipt.'],
            ]);
        }

        $document = $this->builder->void([
            'chars_per_line' => 32,
            'outlet' => $this->outletContext($outlet),
            'order' => $orderContext,
        ]);

        $route = $this->findRoute((int) $outlet->id, PrintStationRoute::DOCUMENT_VOID, PrintStationRoute::DOCUMENT_RECEIPT);

        return [$this->persistJob(
            outlet: $outlet,
            actor: $actor,
            documentType: PrintJob::TYPE_VOID,
            document: $document,
            printer: $route?->printer,
            stationKey: $route->station_key ?? 'cashier',
            stationName: $route->name ?? 'Kasir',
            referenceType: $referenceType,
            referenceId: $referenceId,
            referenceNumber: $referenceNumber,
            batchId: $batchId,
            isReprint: false,
            copyNumber: 1,
            reason: null,
            approvedBy: null,
            sourceJobId: null,
            eventType: PrintJobEvent::EVENT_CREATED,
            idempotencyKey: $idempotencyKey,
        )];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<PrintJob>
     */
    private function shiftReportJobs(
        Outlet $outlet,
        CashierShift $shift,
        User $actor,
        array $data,
        string $batchId,
        ?string $idempotencyKey,
    ): array {
        if ((int) $shift->outlet_id !== (int) $outlet->id) {
            throw ValidationException::withMessages(['shift_id' => ['The shift does not belong to this outlet.']]);
        }

        $shift->loadMissing(['user', 'reconciliation']);
        $reconciliation = $shift->reconciliation;

        if ($reconciliation instanceof CashierShiftReconciliation) {
            $summary = [
                'opening_balance' => (string) $reconciliation->opening_balance,
                'cash_sales_gross' => (string) $reconciliation->cash_sales_gross,
                'in_shift_void_cash_total' => (string) $reconciliation->in_shift_void_cash_total,
                'aggregator_sales_total' => (string) $reconciliation->aggregator_sales_total,
                'in_shift_void_aggregator_total' => (string) $reconciliation->in_shift_void_aggregator_total,
                'cash_in_total' => (string) $reconciliation->cash_in_total,
                'cash_out_total' => (string) $reconciliation->cash_out_total,
                'expected_balance' => (string) $reconciliation->expected_balance,
                'closing_balance' => (string) $reconciliation->closing_balance,
                'variance' => (string) $reconciliation->variance,
                'order_count_completed' => (int) $reconciliation->order_count_completed,
                'order_count_voided_in_shift' => (int) $reconciliation->order_count_voided_in_shift,
                'cash_rounding_total' => (string) $reconciliation->cash_rounding_total,
                'non_cash_direct_sales_total' => (string) $reconciliation->non_cash_direct_sales_total,
                'in_shift_void_non_cash_direct_total' => (string) $reconciliation->in_shift_void_non_cash_direct_total,
                'payment_method_breakdown' => $reconciliation->payment_method_breakdown_snapshot ?? [],
            ];
            $blindClose = (bool) $reconciliation->blind_close_applied
                || ($actor->roleValue() === 'cashier' && $this->isBlindCloseEnabled((int) $outlet->id));
        } else {
            $summary = $this->reconciliation->summarise($shift, $shift->ended_at ?? now())->toArray();
            $summary['closing_balance'] = null;
            $summary['variance'] = null;
            $blindClose = $actor->roleValue() === 'cashier' && $this->isBlindCloseEnabled((int) $outlet->id);
        }

        $cashier = $shift->getRelation('user');
        $document = $this->builder->shiftReport([
            'chars_per_line' => 32,
            'outlet' => $this->outletContext($outlet),
            'shift' => [
                'id' => (int) $shift->id,
                'cashier_username' => $cashier instanceof User ? $cashier->username : $actor->username,
                'opened_at' => $this->localTime($outlet, $shift->started_at),
                'closed_at' => $shift->ended_at !== null ? $this->localTime($outlet, $shift->ended_at) : '-',
                'status' => $shift->status,
            ],
            'summary' => $summary,
            'blind_close' => $blindClose,
        ]);

        $route = $this->findRoute((int) $outlet->id, PrintStationRoute::DOCUMENT_SHIFT_REPORT, PrintStationRoute::DOCUMENT_RECEIPT);

        return [$this->persistJob(
            outlet: $outlet,
            actor: $actor,
            documentType: PrintJob::TYPE_SHIFT_REPORT,
            document: $document,
            printer: $route?->printer,
            stationKey: $route->station_key ?? 'cashier',
            stationName: $route->name ?? 'Kasir',
            referenceType: 'cashier_shift',
            referenceId: (int) $shift->id,
            referenceNumber: 'SHIFT-'.$shift->id,
            batchId: $batchId,
            isReprint: false,
            copyNumber: 1,
            reason: null,
            approvedBy: null,
            sourceJobId: null,
            eventType: PrintJobEvent::EVENT_CREATED,
            idempotencyKey: $idempotencyKey,
        )];
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function persistJob(
        Outlet $outlet,
        User $actor,
        string $documentType,
        array $document,
        ?OutletPrinter $printer,
        string $stationKey,
        ?string $stationName,
        ?string $referenceType,
        ?int $referenceId,
        ?string $referenceNumber,
        string $batchId,
        bool $isReprint,
        int $copyNumber,
        ?string $reason,
        ?string $approvedBy,
        ?int $sourceJobId,
        string $eventType,
        ?string $idempotencyKey = null,
        ?int $charsOverride = null,
    ): PrintJob {
        $width = $charsOverride ?? $printer->chars_per_line ?? 32;

        if (! in_array($width, OutletPrinter::CHARS_PER_LINE_OPTIONS, true)) {
            $width = 32;
        }

        $document['chars_per_line'] = $width;
        $document['is_reprint'] = $isReprint;
        $document['copy_number'] = max(1, $copyNumber);
        $document['reprint_reason'] = $reason;

        if ($isReprint) {
            // Defense in depth: never persist or preview a drawer pulse on a reprint.
            $document['open_drawer'] = false;
        }

        $content = $this->builder->render($document);
        $byteLength = strlen($content);

        if ($byteLength > PrintJob::MAX_BYTES) {
            throw ValidationException::withMessages([
                'document' => ['Print job exceeds the 256 KB size limit.'],
            ]);
        }

        $job = PrintJob::query()->create([
            'batch_id' => $batchId,
            'outlet_id' => (int) $outlet->id,
            'printer_id' => $printer?->id,
            'printer_name_snapshot' => $printer?->name,
            'station_key' => $stationKey,
            'station_name_snapshot' => $stationName,
            'document_type' => $documentType,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'reference_number' => $referenceNumber,
            'source_job_id' => $sourceJobId,
            'is_reprint' => $isReprint,
            'copy_number' => max(1, $copyNumber),
            'reprint_reason' => $reason,
            'requested_by' => $actor->id,
            'approved_by' => $approvedBy,
            'idempotency_key' => $idempotencyKey,
            'status' => PrintJob::STATUS_PENDING,
            'chars_per_line' => $width,
            'payload' => $document,
            'content_base64' => base64_encode($content),
            'content_sha256' => hash('sha256', $content),
            'byte_length' => $byteLength,
            'attempts' => 0,
        ]);

        PrintJobEvent::query()->create([
            'print_job_id' => $job->id,
            'event_type' => $eventType,
            'actor_id' => $actor->id,
            'payload' => [
                'document_type' => $documentType,
                'copy_number' => max(1, $copyNumber),
                'is_reprint' => $isReprint,
                'source_job_id' => $sourceJobId,
                'reason' => $reason,
            ],
        ]);

        return $job;
    }

    private function findRoute(
        int $outletId,
        string $documentType,
        ?string $fallbackDocumentType = null,
    ): ?PrintStationRoute {
        $base = PrintStationRoute::query()
            ->where('outlet_id', $outletId)
            ->where('is_active', true)
            ->whereNull('product_category_id')
            ->whereHas('printer', fn ($q) => $q->where('is_active', true))
            ->with('printer')
            ->orderBy('id');

        $route = (clone $base)->where('document_type', $documentType)->first();

        if ($route !== null || $fallbackDocumentType === null) {
            return $route;
        }

        return (clone $base)->where('document_type', $fallbackDocumentType)->first();
    }

    /**
     * @return array{index:int,count:int}|null
     */
    private function equalSplitForOrder(Order $order): ?array
    {
        if ($order->equal_split_parent_bill_id === null) {
            return null;
        }

        $share = OpenBill::query()
            ->where('settled_order_id', $order->id)
            ->first();

        if ($share === null || $share->equal_split_index === null || $share->equal_split_count === null) {
            return null;
        }

        return [
            'index' => (int) $share->equal_split_index,
            'count' => (int) $share->equal_split_count,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizePrinterData(array $data, ?OutletPrinter $printer): array
    {
        $connection = (string) ($data['connection_type'] ?? $printer->connection_type ?? '');

        if (! in_array($connection, OutletPrinter::CONNECTION_TYPES, true)) {
            throw ValidationException::withMessages([
                'connection_type' => ['The connection type must be network or usb.'],
            ]);
        }

        $chars = (int) ($data['chars_per_line'] ?? $printer->chars_per_line ?? 32);

        if (! in_array($chars, OutletPrinter::CHARS_PER_LINE_OPTIONS, true)) {
            throw ValidationException::withMessages([
                'chars_per_line' => ['The chars per line must be 32, 42 or 48.'],
            ]);
        }

        $name = trim((string) ($data['name'] ?? $printer->name ?? ''));

        if ($name === '' || mb_strlen($name) > 80) {
            throw ValidationException::withMessages(['name' => ['The printer name is required (max 80 characters).']]);
        }

        $host = null;
        $port = null;
        $usbPath = null;

        if ($connection === OutletPrinter::CONNECTION_NETWORK) {
            $host = trim((string) ($data['host'] ?? $printer->host ?? ''));
            $port = (int) ($data['port'] ?? $printer->port ?? 9100);

            if ($host === '' || strlen($host) > 255) {
                throw ValidationException::withMessages(['host' => ['The network printer host is required.']]);
            }

            if ($port < 1 || $port > 65535) {
                throw ValidationException::withMessages(['port' => ['The port must be between 1 and 65535.']]);
            }
        } else {
            $usbPath = trim((string) ($data['usb_path'] ?? $printer->usb_path ?? ''));

            if ($usbPath === '' || strlen($usbPath) > 255) {
                throw ValidationException::withMessages(['usb_path' => ['The USB device path is required.']]);
            }
        }

        return [
            'name' => $name,
            'connection_type' => $connection,
            'host' => $host,
            'port' => $port,
            'usb_path' => $usbPath,
            'chars_per_line' => $chars,
            'supports_cash_drawer' => (bool) ($data['supports_cash_drawer'] ?? $printer->supports_cash_drawer ?? true),
            'is_active' => (bool) ($data['is_active'] ?? $printer->is_active ?? true),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeRouteData(array $data, ?PrintStationRoute $route, int $outletId): array
    {
        $documentType = (string) ($data['document_type'] ?? $route->document_type ?? '');

        if (! in_array($documentType, PrintStationRoute::DOCUMENT_TYPES, true)) {
            throw ValidationException::withMessages(['document_type' => ['Invalid document type.']]);
        }

        $stationKey = trim((string) ($data['station_key'] ?? $route->station_key ?? ''));
        $name = trim((string) ($data['name'] ?? $route->name ?? ''));
        $printerId = (int) ($data['printer_id'] ?? $route->printer_id ?? 0);
        $categoryId = array_key_exists('product_category_id', $data)
            ? ($data['product_category_id'] === null ? null : (int) $data['product_category_id'])
            : $route?->product_category_id;

        if ($stationKey === '' || preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', $stationKey) !== 1) {
            throw ValidationException::withMessages(['station_key' => ['Station key must be lowercase letters, numbers, dash or underscore.']]);
        }

        if ($name === '' || mb_strlen($name) > 64) {
            throw ValidationException::withMessages(['name' => ['The station name is required (max 64 characters).']]);
        }

        $printer = OutletPrinter::query()->where('outlet_id', $outletId)->find($printerId);

        if ($printer === null) {
            throw ValidationException::withMessages(['printer_id' => ['The selected printer does not belong to this outlet.']]);
        }

        if ($categoryId !== null) {
            if ($documentType !== PrintStationRoute::DOCUMENT_KOT) {
                throw ValidationException::withMessages(['product_category_id' => ['Category routing is only valid for KOT.']]);
            }

            if (! ProductCategory::query()->whereKey($categoryId)->exists()) {
                throw ValidationException::withMessages(['product_category_id' => ['The selected product category does not exist.']]);
            }
        }

        return [
            'station_key' => $stationKey,
            'name' => $name,
            'document_type' => $documentType,
            'product_category_id' => $categoryId,
            'printer_id' => $printer->id,
            'is_active' => (bool) ($data['is_active'] ?? $route->is_active ?? true),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{type:string|null,id:int|null}
     */
    private function expectedReference(string $documentType, array $data): array
    {
        if ($documentType === PrintJob::TYPE_RECEIPT) {
            return ['type' => 'order', 'id' => isset($data['order_id']) ? (int) $data['order_id'] : null];
        }

        if ($documentType === PrintJob::TYPE_KOT || $documentType === PrintJob::TYPE_PROFORMA) {
            return ['type' => 'open_bill', 'id' => isset($data['open_bill_id']) ? (int) $data['open_bill_id'] : null];
        }

        if ($documentType === PrintJob::TYPE_VOID) {
            if (isset($data['order_id'])) {
                return ['type' => 'order', 'id' => (int) $data['order_id']];
            }

            return ['type' => 'open_bill_item', 'id' => isset($data['open_bill_item_id']) ? (int) $data['open_bill_item_id'] : null];
        }

        return ['type' => 'cashier_shift', 'id' => isset($data['shift_id']) ? (int) $data['shift_id'] : null];
    }

    private function assertPrinterNameUnique(int $outletId, string $name, ?int $ignoreId = null): void
    {
        $query = OutletPrinter::query()
            ->where('outlet_id', $outletId)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)]);

        if ($ignoreId !== null) {
            $query->whereKeyNot($ignoreId);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'name' => ['A printer with this name already exists at the outlet.'],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function assertRouteUnique(int $outletId, array $attributes, ?int $ignoreId = null): void
    {
        $query = PrintStationRoute::query()->where('outlet_id', $outletId);

        if ($ignoreId !== null) {
            $query->whereKeyNot($ignoreId);
        }

        if ($attributes['product_category_id'] !== null) {
            $exists = (clone $query)
                ->where('product_category_id', $attributes['product_category_id'])
                ->exists();

            if ($exists) {
                throw ValidationException::withMessages([
                    'product_category_id' => ['This product category already has a KOT route.'],
                ]);
            }

            return;
        }

        $exists = (clone $query)
            ->whereNull('product_category_id')
            ->where('document_type', $attributes['document_type'])
            ->where('station_key', $attributes['station_key'])
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'station_key' => ['A route for this document type and station already exists.'],
            ]);
        }
    }

    /**
     * @return array{name:string,address:string|null,phone:string|null}
     */
    private function outletContext(Outlet $outlet): array
    {
        return [
            'name' => (string) $outlet->name,
            'address' => $outlet->address,
            'phone' => $outlet->phone,
        ];
    }

    private function connectionLabel(OutletPrinter $printer): string
    {
        if ($printer->connection_type === OutletPrinter::CONNECTION_NETWORK) {
            return $printer->host.':'.$printer->port;
        }

        return (string) $printer->usb_path;
    }

    private function localTime(Outlet $outlet, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '-';
        }

        try {
            $timezone = (string) ($outlet->timezone ?: config('app.timezone', 'Asia/Jakarta'));
            $date = $value instanceof CarbonInterface ? $value->copy() : Carbon::parse((string) $value);

            return $date->setTimezone($timezone)->format('d/m/Y H:i');
        } catch (Throwable) {
            return '-';
        }
    }

    private function username(?string $userId, User $fallback): string
    {
        if ($userId === null || $userId === '') {
            return (string) $fallback->username;
        }

        $user = User::query()->find($userId);

        return $user->username ?? $userId;
    }

    private function reprintRoot(PrintJob $job): PrintJob
    {
        if ($job->source_job_id === null) {
            return $job;
        }

        return PrintJob::query()->find($job->source_job_id) ?? $job;
    }

    private function nextReprintCopy(PrintJob $root): int
    {
        $max = (int) PrintJob::query()
            ->where('id', $root->id)
            ->orWhere('source_job_id', $root->id)
            ->max('copy_number');

        return max(1, $max) + 1;
    }

    /**
     * @return array<string, mixed>
     */
    private function documentFromPayload(mixed $payload): array
    {
        if (! is_array($payload)) {
            throw ValidationException::withMessages(['payload' => ['The print job has no preview payload.']]);
        }

        return $payload;
    }

    private function diningSettings(int $outletId): OutletDiningSetting
    {
        return OutletDiningSetting::query()->firstOrCreate(
            ['outlet_id' => $outletId],
            [
                'enforce_stock_soft_check' => true,
                'require_pin_for_reprint' => false,
                'allow_hold_without_table' => true,
                'version' => 0,
            ],
        );
    }

    private function assertOutletActive(int $outletId): void
    {
        $outlet = Outlet::query()->find($outletId);

        if ($outlet === null || ! $outlet->is_active) {
            throw new ConflictHttpException('outlet_inactive');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function requiredInt(array $data, string $key): int
    {
        $value = $data[$key] ?? null;

        if (! is_numeric($value) || (int) $value < 1) {
            throw ValidationException::withMessages([$key => ["The {$key} field is required."]]);
        }

        return (int) $value;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function intValue(array $data, string $key, int $default): int
    {
        return isset($data[$key]) && is_numeric($data[$key]) ? (int) $data[$key] : $default;
    }

    private function truncate(?string $value, int $length): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        return mb_substr($trimmed, 0, $length);
    }
}
