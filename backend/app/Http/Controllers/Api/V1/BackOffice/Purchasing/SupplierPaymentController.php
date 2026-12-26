<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Purchasing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Purchasing\IndexSupplierPaymentRequest;
use App\Http\Requests\Purchasing\StoreSupplierPaymentRequest;
use App\Http\Requests\Purchasing\VoidSupplierPaymentRequest;
use App\Http\Resources\SupplierInvoiceResource;
use App\Http\Resources\SupplierPaymentResource;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Services\SupplierInvoiceService;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class SupplierPaymentController extends Controller
{
    public function __construct(
        private readonly SupplierInvoiceService $service,
        private readonly OutletContext $outletContext,
    ) {}

    public function index(IndexSupplierPaymentRequest $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', SupplierPayment::class);
        $validated = $request->validated();
        $perPage = (int) ($validated['per_page'] ?? 15);
        $filters = collect($validated)->except(['page', 'per_page'])->reject(
            fn ($value) => $value === null || $value === ''
        )->all();

        return SupplierPaymentResource::collection(
            $this->service->getPayments($this->outletContext->id(), $filters, $perPage)
        );
    }

    public function show(int $id): JsonResponse
    {
        $payment = $this->service->findPayment($id, $this->outletContext->id());
        $this->authorize('view', $payment);

        return response()->json(['data' => new SupplierPaymentResource($payment)]);
    }

    public function store(StoreSupplierPaymentRequest $request, ?int $invoiceId = null): JsonResponse
    {
        $this->authorize('create', SupplierPayment::class);
        $validated = $request->validated();
        $resolvedInvoiceId = $invoiceId ?? (int) ($validated['supplier_invoice_id'] ?? $validated['invoice_id'] ?? 0);
        if ($resolvedInvoiceId <= 0) {
            throw ValidationException::withMessages([
                'supplier_invoice_id' => ['The supplier invoice is required.'],
            ]);
        }

        /** @var User $actor */
        $actor = $request->user();
        $result = $this->service->createPayment(
            $resolvedInvoiceId,
            $this->outletContext->id(),
            $validated,
            $this->requiredIdempotencyKey($request),
            $actor,
        );

        $response = response()->json([
            'message' => $result['replayed'] ? 'Supplier payment was already recorded.' : 'Supplier payment recorded.',
            'data' => new SupplierPaymentResource($result['payment']),
            'invoice' => new SupplierInvoiceResource($result['invoice']),
        ], $result['replayed'] ? Response::HTTP_OK : Response::HTTP_CREATED);

        if ($result['replayed']) {
            $response->header('Idempotent-Replay', 'true');
        }

        return $response;
    }

    public function void(VoidSupplierPaymentRequest $request, int $id): JsonResponse
    {
        $outletId = $this->outletContext->id();
        $existing = $this->service->findPayment($id, $outletId);
        $this->authorize('void', $existing);
        /** @var User $actor */
        $actor = $request->user();
        $validated = $request->validated();
        $result = $this->service->voidPayment(
            $id,
            $outletId,
            (int) $validated['version'],
            (string) $validated['reason'],
            $actor,
        );

        return response()->json([
            'message' => 'Supplier payment voided.',
            'data' => new SupplierPaymentResource($result['payment']),
            'invoice' => new SupplierInvoiceResource($result['invoice']),
        ]);
    }

    private function requiredIdempotencyKey(Request $request): string
    {
        $key = $request->header('Idempotency-Key');

        if ($key === null) {
            throw ValidationException::withMessages([
                'idempotency_key' => ['The Idempotency-Key header is required for this request.'],
            ]);
        }

        $key = trim($key);

        if ($key === '' || mb_strlen($key) > 100) {
            throw ValidationException::withMessages([
                'idempotency_key' => ['The Idempotency-Key header must be 1-100 characters.'],
            ]);
        }

        return $key;
    }
}
