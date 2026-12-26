<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Pos\Dining;

use App\Contracts\Repositories\OutletPaymentSettingRepositoryInterface;
use App\Exceptions\NoOpenShiftException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Dining\EqualSplitOpenBillRequest;
use App\Http\Requests\Dining\MoveGroupOpenBillRequest;
use App\Http\Requests\Dining\SplitOpenBillRequest;
use App\Http\Resources\DiningAreaResource;
use App\Http\Resources\OpenBillResource;
use App\Http\Resources\OrderPosResource;
use App\Models\CashierShift;
use App\Models\OpenBillItem;
use App\Models\User;
use App\Services\CashierShiftService;
use App\Services\Dining\OpenBillService;
use App\Services\Dining\OpenBillSettleService;
use App\Support\BcMath;
use App\Support\IdempotencyKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * POS Open Bill & dining endpoints (PRD-SR-OBL-001).
 *
 * Every action is scoped to the authenticated cashier's open shift outlet.
 */
class DiningController extends Controller
{
    public function __construct(
        private readonly OpenBillService $openBills,
        private readonly OpenBillSettleService $settleService,
        private readonly CashierShiftService $cashierShifts,
    ) {}

    public function areas(): JsonResponse
    {
        $shift = $this->activeShift();

        return response()->json([
            'data' => DiningAreaResource::collection($this->openBills->areasWithTables((int) $shift->outlet_id)),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $shift = $this->activeShift();
        $paginator = $this->openBills->paginateOpen((int) $shift->outlet_id, $request->query(), (int) $request->query('per_page', 15));

        return response()->json([
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $shift = $this->activeShift();
        $bill = $this->openBills->find($id, (int) $shift->outlet_id);

        return response()->json(['data' => new OpenBillResource($bill)]);
    }

    public function store(Request $request): JsonResponse
    {
        $shift = $this->activeShift();
        $data = $request->validate([
            'channel_id' => ['required', 'integer', 'min:1'],
            'dining_table_id' => ['nullable', 'integer', 'min:1'],
            'guest_label' => ['nullable', 'string', 'max:64'],
        ]);

        $data['idempotency_key'] = null;
        $data['request_fingerprint'] = null;

        $bill = $this->openBills->open($shift, $data, $request->user());

        return response()->json(['data' => new OpenBillResource($bill)], Response::HTTP_CREATED);
    }

    public function storeItem(Request $request, int $id): JsonResponse
    {
        $shift = $this->activeShift();
        $bill = $this->openBills->find($id, (int) $shift->outlet_id);
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0'],
            'variant_id' => ['required', 'integer', 'min:1'],
            'quantity' => ['required', 'integer', 'min:1', 'max:999'],
            'selected_option_ids' => ['sometimes', 'array', 'max:50'],
            'selected_option_ids.*' => ['integer', 'min:1', 'distinct'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $item = $this->openBills->addItem($shift, $bill, $data, $request->user());

        return response()->json([
            'data' => ['item_id' => $item->id, 'version' => (int) $bill->fresh()->version],
        ], Response::HTTP_CREATED);
    }

    public function updateItem(Request $request, int $id, int $item): JsonResponse
    {
        $shift = $this->activeShift();
        $bill = $this->openBills->find($id, (int) $shift->outlet_id);
        $line = OpenBillItem::query()->where('open_bill_id', $bill->id)->findOrFail($item);
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0'],
            'quantity' => ['required', 'integer', 'min:1', 'max:999'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $updated = $this->openBills->updateItem($shift, $bill, $line, $data, $request->user());

        return response()->json(['data' => ['item_id' => $updated->id, 'version' => (int) $bill->fresh()->version]]);
    }

    public function destroyItem(Request $request, int $id, int $item): JsonResponse
    {
        $shift = $this->activeShift();
        $bill = $this->openBills->find($id, (int) $shift->outlet_id);
        $line = OpenBillItem::query()->where('open_bill_id', $bill->id)->findOrFail($item);
        $data = $request->validate(['expected_version' => ['required', 'integer', 'min:0']]);

        $this->openBills->removeItem($shift, $bill, $line, (int) $data['expected_version']);

        return response()->json(['data' => ['version' => (int) $bill->fresh()->version]]);
    }

    public function fire(Request $request, int $id): JsonResponse
    {
        $shift = $this->activeShift();
        $bill = $this->openBills->find($id, (int) $shift->outlet_id);
        $data = $request->validate(['expected_version' => ['required', 'integer', 'min:0']]);
        $key = IdempotencyKey::normalize((string) $request->header('Idempotency-Key', ''));

        return response()->json([
            'data' => $this->openBills->fire($shift, $bill, (int) $data['expected_version'], $key, $request->user()),
        ]);
    }

    public function voidItem(Request $request, int $id, int $item): JsonResponse
    {
        $shift = $this->activeShift();
        $bill = $this->openBills->find($id, (int) $shift->outlet_id);
        $line = OpenBillItem::query()->where('open_bill_id', $bill->id)->findOrFail($item);
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
            'approval_username' => ['nullable', 'string', 'max:100'],
            'approval_pin' => ['nullable', 'string', 'size:6', 'regex:/^[0-9]+$/'],
        ]);
        $key = IdempotencyKey::normalize((string) $request->header('Idempotency-Key', ''));

        $voided = $this->openBills->voidItem(
            $shift,
            $bill,
            $line,
            (int) $data['expected_version'],
            (string) $data['reason'],
            $key,
            $request->user(),
            $data['approval_username'] ?? null,
            $data['approval_pin'] ?? null,
        );

        return response()->json(['data' => ['item_id' => $voided->id, 'status' => $voided->status, 'version' => (int) $bill->fresh()->version]]);
    }

    public function moveTable(Request $request, int $id): JsonResponse
    {
        $shift = $this->activeShift();
        $bill = $this->openBills->find($id, (int) $shift->outlet_id);
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0'],
            'target_dining_table_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $key = IdempotencyKey::normalize((string) $request->header('Idempotency-Key', ''));

        $moved = $this->openBills->moveTable(
            $shift,
            $bill,
            $data['target_dining_table_id'] ?? null,
            (int) $data['expected_version'],
            $key,
            $request->user(),
        );

        return response()->json(['data' => new OpenBillResource($moved)]);
    }

    public function merge(Request $request, int $id): JsonResponse
    {
        $shift = $this->activeShift();
        $target = $this->openBills->find($id, (int) $shift->outlet_id);
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0'],
            'source_bill_id' => ['required', 'integer', 'min:1'],
            'source_expected_version' => ['required', 'integer', 'min:0'],
            'approval_username' => ['nullable', 'string', 'max:100'],
            'approval_pin' => ['nullable', 'string', 'size:6', 'regex:/^[0-9]+$/'],
        ]);
        $source = $this->openBills->find((int) $data['source_bill_id'], (int) $shift->outlet_id);
        $key = IdempotencyKey::normalize((string) $request->header('Idempotency-Key', ''));

        $merged = $this->openBills->merge(
            $shift,
            $target,
            $source,
            (int) $data['expected_version'],
            (int) $data['source_expected_version'],
            $key,
            $request->user(),
            $data['approval_username'] ?? null,
            $data['approval_pin'] ?? null,
        );

        return response()->json(['data' => new OpenBillResource($merged)]);
    }

    public function printProforma(Request $request, int $id): JsonResponse
    {
        $shift = $this->activeShift();
        $bill = $this->openBills->find($id, (int) $shift->outlet_id);
        $data = $request->validate([
            'approval_username' => ['nullable', 'string', 'max:100'],
            'approval_pin' => ['nullable', 'string', 'size:6', 'regex:/^[0-9]+$/'],
        ]);

        $printed = $this->openBills->printProforma($shift, $bill, $request->user(), $data['approval_username'] ?? null, $data['approval_pin'] ?? null);

        return response()->json(['data' => new OpenBillResource($printed)]);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $shift = $this->activeShift();
        $bill = $this->openBills->find($id, (int) $shift->outlet_id);
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
            'approval_username' => ['nullable', 'string', 'max:100'],
            'approval_pin' => ['nullable', 'string', 'size:6', 'regex:/^[0-9]+$/'],
        ]);
        $key = IdempotencyKey::normalize((string) $request->header('Idempotency-Key', ''));

        $cancelled = $this->openBills->cancel(
            $shift,
            $bill,
            (int) $data['expected_version'],
            (string) $data['reason'],
            $key,
            $request->user(),
            $data['approval_username'] ?? null,
            $data['approval_pin'] ?? null,
        );

        return response()->json(['data' => new OpenBillResource($cancelled)]);
    }

    public function split(SplitOpenBillRequest $request, int $id): JsonResponse
    {
        $shift = $this->activeShift();
        $bill = $this->openBills->find($id, (int) $shift->outlet_id);
        $key = IdempotencyKey::normalize((string) $request->header('Idempotency-Key', ''));

        $result = $this->openBills->split(
            $shift,
            $bill,
            $request->validated(),
            $key,
            $request->user(),
        );

        $response = response()->json([
            'data' => [
                'source_bill' => new OpenBillResource($result['source_bill']),
                'child_bill' => new OpenBillResource($result['child_bill']),
            ],
        ], Response::HTTP_CREATED);

        if ($result['replayed']) {
            $response->header('Idempotent-Replay', 'true');
        }

        return $response;
    }

    public function equalSplit(EqualSplitOpenBillRequest $request, int $id): JsonResponse
    {
        $shift = $this->activeShift();
        $bill = $this->openBills->find($id, (int) $shift->outlet_id);
        $key = IdempotencyKey::normalize((string) $request->header('Idempotency-Key', ''));

        $result = $this->openBills->equalSplit(
            $shift,
            $bill,
            $request->validated(),
            $key,
            $request->user(),
        );

        $response = response()->json([
            'data' => [
                'source_bill' => new OpenBillResource($result['source_bill']),
                'parent_bill' => new OpenBillResource($result['parent_bill']),
                'share_bills' => array_map(
                    static fn ($share): OpenBillResource => new OpenBillResource($share),
                    $result['share_bills'],
                ),
            ],
        ], Response::HTTP_CREATED);

        if ($result['replayed']) {
            $response->header('Idempotent-Replay', 'true');
        }

        return $response;
    }

    public function moveGroup(MoveGroupOpenBillRequest $request, int $id): JsonResponse
    {
        $shift = $this->activeShift();
        $bill = $this->openBills->find($id, (int) $shift->outlet_id);
        $data = $request->validated();
        $key = IdempotencyKey::normalize((string) $request->header('Idempotency-Key', ''));

        $moved = $this->openBills->moveGroup(
            $shift,
            $bill,
            isset($data['target_dining_table_id']) ? (int) $data['target_dining_table_id'] : null,
            (int) $data['expected_group_version'],
            (int) $data['expected_bill_version'],
            $key,
            $request->user(),
            isset($data['reason']) ? (string) $data['reason'] : null,
        );

        return response()->json(['data' => new OpenBillResource($moved)]);
    }

    public function quote(int $id): JsonResponse
    {
        $shift = $this->activeShift();
        $bill = $this->openBills->find($id, (int) $shift->outlet_id);
        $pricing = $this->openBills->quote($bill, (int) $shift->outlet_id);
        $settings = app(OutletPaymentSettingRepositoryInterface::class)
            ->forOutlet((int) $shift->outlet_id);

        return response()->json([
            'data' => [
                'bill_id' => $bill->id,
                'bill_number' => $bill->bill_number,
                'bill_version' => (int) $bill->version,
                'subtotal_amount' => $pricing->subtotalAmount,
                'service_charge_amount' => $pricing->serviceChargeAmount,
                'item_tax_amount' => $pricing->itemTaxAmount,
                'service_charge_tax_amount' => $pricing->serviceChargeTaxAmount,
                'tax_amount' => $pricing->taxAmount,
                'rounding_amount' => $pricing->roundingAmount,
                'grand_total' => $pricing->grandTotal,
                'payment_policy' => [
                    'cash_rounding_mode' => $settings->cash_rounding_mode,
                    'enabled_payment_methods' => $settings->enabled_payment_methods,
                    'require_reference_for_edc' => (bool) $settings->require_reference_for_edc,
                    'require_reference_for_transfer' => (bool) $settings->require_reference_for_transfer,
                    'max_split_payments' => (int) $settings->max_split_payments,
                    'qris_mode' => $settings->qris_mode,
                    'gateway_enabled' => (bool) $settings->gateway_enabled,
                    'gateway_provider' => $settings->gateway_provider,
                ],
                'items' => $bill->items
                    ->where('status', OpenBillItem::STATUS_FIRED)
                    ->values()
                    ->map(fn (OpenBillItem $item): array => [
                        'item_id' => $item->id,
                        'product_name' => $item->product_name_snapshot,
                        'variant_name' => $item->variant_name_snapshot,
                        'quantity' => $item->quantity,
                        'unit_price' => BcMath::round(
                            bcadd((string) $item->unit_price_snapshot, (string) $item->modifiers_unit_total_snapshot, 8),
                            2,
                        ),
                        'line_subtotal' => $item->line_subtotal_snapshot,
                        'modifiers' => $item->modifiers->map(fn ($modifier): array => [
                            'option_name' => $modifier->option_name_snapshot,
                            'price_delta' => $modifier->price_delta_snapshot,
                        ])->all(),
                    ])
                    ->all(),
            ],
        ]);
    }

    public function settle(Request $request, int $id): JsonResponse
    {
        $shift = $this->activeShift();
        $bill = $this->openBills->find($id, (int) $shift->outlet_id);
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0'],
            'expected_grand_total' => ['required', 'string', 'regex:/^\d{1,16}(\.\d{1,2})?$/'],
            'expected_rounding_mode' => ['nullable', 'string', 'in:none,nearest_100,nearest_500,down_100,down_500'],
            'payments' => ['required', 'array', 'min:1', 'max:10'],
            'payments.*.payment_method' => ['required', 'string', 'in:cash,qris,edc_debit,edc_credit,bank_transfer'],
            'payments.*.amount' => ['required', 'string', 'regex:/^\d{1,16}(\.\d{1,2})?$/'],
            'payments.*.cash_received' => ['nullable', 'string', 'regex:/^\d{1,16}(\.\d{1,2})?$/'],
            'payments.*.reference_number' => ['nullable', 'string', 'max:64'],
            'payments.*.issuer_label' => ['nullable', 'string', 'max:32'],
            'payments.*.card_last4' => ['nullable', 'string', 'regex:/^[0-9]{4}$/'],
            'payments.*.provider' => ['prohibited'],
            'payments.*.external_payment_id' => ['prohibited'],
            'payments.*.rounding_amount' => ['prohibited'],
        ]);
        $key = IdempotencyKey::normalize((string) $request->header('Idempotency-Key', ''));

        $order = $this->settleService->settle(
            $shift,
            $bill,
            (int) $data['expected_version'],
            (string) $data['expected_grand_total'],
            $data['expected_rounding_mode'] ?? null,
            array_values($data['payments']),
            $key,
            $request->user(),
        );

        $response = response()->json([
            'data' => new OrderPosResource($order->load(['items.modifiers', 'payments', 'salesChannel'])),
        ], Response::HTTP_CREATED);

        if ((bool) $order->wasRecentlyCreated === false) {
            $response->header('Idempotent-Replay', 'true');
        }

        return $response;
    }

    private function activeShift(): CashierShift
    {
        /** @var User $user */
        $user = request()->user();
        $shift = $this->cashierShifts->getActiveShiftForUser((string) $user->id);

        if ($shift === null) {
            throw new NoOpenShiftException;
        }

        return $shift;
    }
}
