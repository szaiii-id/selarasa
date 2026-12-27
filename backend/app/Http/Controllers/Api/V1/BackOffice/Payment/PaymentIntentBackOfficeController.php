<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Payment;

use App\Exceptions\PaymentIntentConflictException;
use App\Exceptions\PaymentRefundConflictException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payment\ResolveUnsettledIntentRequest;
use App\Http\Requests\Payment\StorePaymentRefundRequest;
use App\Http\Resources\PaymentIntentBackOfficeResource;
use App\Http\Resources\PaymentRefundResource;
use App\Models\PaymentIntent;
use App\Services\Payment\PaymentIntentSettlementService;
use App\Services\Payment\PaymentRefundService;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Back Office gateway intent queue, retry, refund and resolution endpoints
 * (PRD-SR-PAY-003 §10.1).
 */
class PaymentIntentBackOfficeController extends Controller
{
    private const FILTER_STATUSES = [
        PaymentIntent::STATUS_PENDING,
        PaymentIntent::STATUS_PENDING_REVIEW,
        PaymentIntent::STATUS_CAPTURED,
        PaymentIntent::STATUS_SETTLED,
        PaymentIntent::STATUS_CAPTURED_UNSETTLED,
        PaymentIntent::STATUS_FAILED,
        PaymentIntent::STATUS_EXPIRED,
        PaymentIntent::STATUS_CANCELLED,
    ];

    public function __construct(
        private readonly PaymentIntentSettlementService $settlement,
        private readonly PaymentRefundService $refunds,
        private readonly OutletContext $outletContext,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', self::FILTER_STATUSES)],
            'source_type' => ['sometimes', 'nullable', 'string', 'in:direct_checkout,open_bill,order_payment,payment_link'],
            'provider' => ['sometimes', 'nullable', 'string', 'in:sandbox,midtrans'],
            'payment_method' => ['sometimes', 'nullable', 'string', 'in:qris,va,ewallet,card_3ds'],
            'channel_provider' => ['sometimes', 'nullable', 'string', 'max:40'],
            'fraud_status' => ['sometimes', 'nullable', 'string', 'in:accept,challenge,deny'],
            'dispute_status' => ['sometimes', 'nullable', 'string', 'in:none,open,won,lost'],
            'payment_link_id' => ['sometimes', 'integer', 'min:1'],
            'is_shift_bound' => ['sometimes', 'boolean'],
            'unsettled' => ['sometimes', 'boolean'],
            'unresolved' => ['sometimes', 'boolean'],
            'settled_after_shift_close' => ['sometimes', 'boolean'],
            'amount_mismatch' => ['sometimes', 'boolean'],
            'has_refunds' => ['sometimes', 'boolean'],
            'refund_outstanding' => ['sometimes', 'boolean'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $outletId = $this->outletContext->id();
        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);

        $query = PaymentIntent::query()
            ->where('outlet_id', $outletId)
            ->with([
                'paymentLink',
                'refunds' => fn ($refunds) => $refunds->with(['paymentIntent', 'orderPayment'])->orderBy('id'),
            ])
            ->orderByDesc('id');

        if ($request->filled('status')) {
            $query->where('status', (string) $request->query('status'));
        }

        if ($request->filled('source_type')) {
            $query->where('source_type', (string) $request->query('source_type'));
        }

        if ($request->filled('provider')) {
            $query->where('provider', (string) $request->query('provider'));
        }

        if ($request->filled('payment_method')) {
            $query->where('payment_method', (string) $request->query('payment_method'));
        }

        if ($request->filled('channel_provider')) {
            $query->where('channel_provider', (string) $request->query('channel_provider'));
        }

        if ($request->filled('fraud_status')) {
            $query->where('fraud_status', (string) $request->query('fraud_status'));
        }

        if ($request->filled('dispute_status')) {
            $query->where('dispute_status', (string) $request->query('dispute_status'));
        }

        if ($request->filled('payment_link_id')) {
            $query->where('payment_link_id', (int) $request->query('payment_link_id'));
        }

        if ($request->has('is_shift_bound')) {
            $query->where('is_shift_bound', $request->boolean('is_shift_bound'));
        }

        if ($request->boolean('unsettled')) {
            $query->where('status', PaymentIntent::STATUS_CAPTURED_UNSETTLED);
        }

        if ($request->boolean('unresolved')) {
            $query->where('status', PaymentIntent::STATUS_CAPTURED_UNSETTLED)
                ->whereNull('unsettled_resolved_at');
        }

        if ($request->has('settled_after_shift_close')) {
            $query->where('settled_after_shift_close', $request->boolean('settled_after_shift_close'));
        }

        if ($request->boolean('amount_mismatch')) {
            $query->whereNotNull('captured_amount')
                ->whereColumn('captured_amount', '<>', 'amount');
        }

        if ($request->boolean('has_refunds')) {
            $query->whereHas('refunds');
        }

        if ($request->boolean('refund_outstanding')) {
            $query->whereHas('refunds', fn ($refunds) => $refunds->whereIn('status', [
                'requested',
                'processing',
                'manual_refund_required',
            ]));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->query('search'));

            if ($search !== '') {
                $query->where(function ($inner) use ($search): void {
                    $inner->where('merchant_order_id', 'ilike', '%'.$search.'%')
                        ->orWhere('external_payment_id', 'ilike', '%'.$search.'%')
                        ->orWhere('uuid', 'ilike', '%'.$search.'%');
                });
            }
        }

        $paginator = $query->paginate($perPage);

        return response()->json([
            'data' => PaymentIntentBackOfficeResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function show(Request $request, string $uuid): JsonResponse
    {
        $intent = $this->findIntent($uuid);

        return response()->json([
            'data' => new PaymentIntentBackOfficeResource($intent->load(['paymentLink', 'refunds' => fn ($q) => $q->with(['paymentIntent', 'orderPayment'])->orderBy('id')])),
        ]);
    }

    public function retrySettle(Request $request, string $uuid): JsonResponse
    {
        $intent = $this->findIntent($uuid);

        if ($intent->status !== PaymentIntent::STATUS_CAPTURED || $intent->settled_order_id !== null) {
            throw PaymentIntentConflictException::invalidIntentState();
        }

        $this->settlement->settleCapturedIntent((int) $intent->id);

        $fresh = $this->findIntent($uuid)->load(['refunds' => fn ($q) => $q->with(['paymentIntent', 'orderPayment'])->orderBy('id')]);

        return response()->json([
            'message' => 'Settlement retried.',
            'data' => new PaymentIntentBackOfficeResource($fresh),
        ]);
    }

    public function resolveUnsettled(ResolveUnsettledIntentRequest $request, string $uuid): JsonResponse
    {
        $intent = $this->refunds->resolveUnsettled(
            $this->outletContext->id(),
            $uuid,
            $request->validated('resolution_note'),
            $request->user(),
        );

        return response()->json([
            'message' => 'Unsettled payment resolved.',
            'data' => new PaymentIntentBackOfficeResource($intent),
        ]);
    }

    public function storeRefund(StorePaymentRefundRequest $request, string $uuid): JsonResponse
    {
        $intent = $this->findIntent($uuid);
        $hasAllocations = is_array($request->validated('allocations') ?? null) && $request->validated('allocations') !== [];

        if ($hasAllocations) {
            $orderId = $intent->settled_order_id !== null
                ? (int) $intent->settled_order_id
                : ($intent->order_id !== null ? (int) $intent->order_id : null);

            if ($orderId === null) {
                throw PaymentRefundConflictException::invalidState();
            }

            $batch = $this->refunds->createForOrder(
                $this->outletContext->id(),
                $orderId,
                $request->validated(),
                (string) $request->validated('idempotency_key'),
                $request->user(),
            );

            $resources = array_map(
                static fn ($refund): array => (new PaymentRefundResource($refund))->toArray($request),
                $batch['refunds'],
            );

            $response = response()->json([
                'data' => $resources[0] ?? null,
                'refunds' => $resources,
            ], Response::HTTP_CREATED);

            if ($batch['replayed']) {
                $response->header('Idempotent-Replay', 'true');
            }

            return $response;
        }

        $result = $this->refunds->create(
            $this->outletContext->id(),
            $uuid,
            $request->validated(),
            (string) $request->validated('idempotency_key'),
            $request->user(),
        );

        $response = response()->json([
            'data' => new PaymentRefundResource($result->refund->load(['items', 'paymentIntent', 'orderPayment'])),
        ], Response::HTTP_CREATED);

        if ($result->replayed) {
            $response->header('Idempotent-Replay', 'true');
        }

        return $response;
    }

    private function findIntent(string $uuid): PaymentIntent
    {
        $intent = PaymentIntent::query()
            ->where('outlet_id', $this->outletContext->id())
            ->where('uuid', $uuid)
            ->first();

        if (! $intent instanceof PaymentIntent) {
            abort(404, 'payment_intent_not_found');
        }

        return $intent;
    }
}
