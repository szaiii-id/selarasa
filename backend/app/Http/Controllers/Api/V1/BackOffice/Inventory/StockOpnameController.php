<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\ApproveStockOpnameRequest;
use App\Http\Requests\Inventory\CancelStockOpnameRequest;
use App\Http\Requests\Inventory\IndexStockOpnameRequest;
use App\Http\Requests\Inventory\RejectStockOpnameRequest;
use App\Http\Requests\Inventory\StockOpnameTransitionRequest;
use App\Http\Requests\Inventory\StoreStockOpnameRequest;
use App\Http\Requests\Inventory\UpdateStockOpnameItemsRequest;
use App\Http\Resources\StockOpnameResource;
use App\Models\StockOpname;
use App\Models\User;
use App\Services\StockOpnameService;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class StockOpnameController extends Controller
{
    public function __construct(
        private readonly StockOpnameService $service,
    ) {}

    public function index(IndexStockOpnameRequest $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', StockOpname::class);

        $validated = $request->validated();
        $perPage = (int) ($validated['per_page'] ?? 15);

        $filters = collect($validated)
            ->except(['page', 'per_page'])
            ->reject(fn ($value) => $value === null || $value === '')
            ->all();

        return StockOpnameResource::collection(
            $this->service->getPaginated(app(OutletContext::class)->id(), $perPage, $filters)
        );
    }

    public function store(StoreStockOpnameRequest $request): JsonResponse
    {
        $this->authorize('create', StockOpname::class);

        /** @var User $actor */
        $actor = $request->user();

        $opname = $this->service->create(
            $actor,
            app(OutletContext::class)->id(),
            $request->validated()
        );

        return response()->json([
            'message' => 'Stock opname session created.',
            'data' => new StockOpnameResource($opname),
        ], Response::HTTP_CREATED);
    }

    public function show(int $id): JsonResponse
    {
        $opname = $this->service->findForOutlet($id, app(OutletContext::class)->id());
        $this->authorize('view', $opname);

        $opname = $this->service->show($id, app(OutletContext::class)->id());

        return response()->json([
            'data' => new StockOpnameResource($opname),
        ], Response::HTTP_OK);
    }

    public function updateItems(UpdateStockOpnameItemsRequest $request, int $id): JsonResponse
    {
        $outletId = app(OutletContext::class)->id();
        $existing = $this->service->findForOutlet($id, $outletId);
        $this->authorize('update', $existing);

        /** @var User $actor */
        $actor = $request->user();
        $validated = $request->validated();

        $opname = $this->service->updateItems(
            $id,
            $actor,
            $outletId,
            (int) $validated['version'],
            array_values($validated['items']),
        );

        return response()->json([
            'message' => 'Stock opname items saved.',
            'data' => new StockOpnameResource($opname),
        ], Response::HTTP_OK);
    }

    public function start(StockOpnameTransitionRequest $request, int $id): JsonResponse
    {
        $outletId = app(OutletContext::class)->id();
        $existing = $this->service->findForOutlet($id, $outletId);
        $this->authorize('start', $existing);

        /** @var User $actor */
        $actor = $request->user();
        $version = $request->validated('version');

        $opname = $this->service->start(
            $id,
            $actor,
            $outletId,
            $version === null ? null : (int) $version,
        );

        return response()->json([
            'message' => 'Stock opname started.',
            'data' => new StockOpnameResource($opname),
        ], Response::HTTP_OK);
    }

    public function refreshSnapshot(StockOpnameTransitionRequest $request, int $id): JsonResponse
    {
        $outletId = app(OutletContext::class)->id();
        $existing = $this->service->findForOutlet($id, $outletId);
        $this->authorize('update', $existing);

        /** @var User $actor */
        $actor = $request->user();
        $version = $request->validated('version');

        $opname = $this->service->refreshSnapshot(
            $id,
            $actor,
            $outletId,
            $version === null ? null : (int) $version,
        );

        return response()->json([
            'message' => 'Stock opname snapshot refreshed.',
            'data' => new StockOpnameResource($opname),
        ], Response::HTTP_OK);
    }

    public function submit(StockOpnameTransitionRequest $request, int $id): JsonResponse
    {
        $outletId = app(OutletContext::class)->id();
        $existing = $this->service->findForOutlet($id, $outletId);
        $this->authorize('submit', $existing);

        /** @var User $actor */
        $actor = $request->user();
        $version = $request->validated('version');

        $opname = $this->service->submit(
            $id,
            $actor,
            $outletId,
            $version === null ? null : (int) $version,
        );

        return response()->json([
            'message' => 'Stock opname submitted for approval.',
            'data' => new StockOpnameResource($opname),
        ], Response::HTTP_OK);
    }

    public function reject(RejectStockOpnameRequest $request, int $id): JsonResponse
    {
        $outletId = app(OutletContext::class)->id();
        $existing = $this->service->findForOutlet($id, $outletId);
        $this->authorize('reject', $existing);

        /** @var User $actor */
        $actor = $request->user();
        $validated = $request->validated();
        $version = $validated['version'] ?? null;

        $opname = $this->service->reject(
            $id,
            $actor,
            $outletId,
            (string) $validated['rejection_reason'],
            $version === null ? null : (int) $version,
        );

        return response()->json([
            'message' => 'Stock opname rejected and returned for recount.',
            'data' => new StockOpnameResource($opname),
        ], Response::HTTP_OK);
    }

    public function cancel(CancelStockOpnameRequest $request, int $id): JsonResponse
    {
        $outletId = app(OutletContext::class)->id();
        $existing = $this->service->findForOutlet($id, $outletId);
        $this->authorize('cancel', $existing);

        /** @var User $actor */
        $actor = $request->user();
        $validated = $request->validated();
        $version = $validated['version'] ?? null;

        $opname = $this->service->cancel(
            $id,
            $actor,
            $outletId,
            (string) $validated['cancel_reason'],
            $version === null ? null : (int) $version,
        );

        return response()->json([
            'message' => 'Stock opname cancelled.',
            'data' => new StockOpnameResource($opname),
        ], Response::HTTP_OK);
    }

    public function approve(ApproveStockOpnameRequest $request, int $id): JsonResponse
    {
        $outletId = app(OutletContext::class)->id();
        $existing = $this->service->findForOutlet($id, $outletId);
        $this->authorize('approve', $existing);

        /** @var User $actor */
        $actor = $request->user();
        $idempotencyKey = $this->requiredIdempotencyKey($request);

        $result = $this->service->approve(
            $id,
            $actor,
            $outletId,
            (int) $request->validated('version'),
            $idempotencyKey,
        );

        $response = response()->json([
            'message' => $result['replayed']
                ? 'Stock opname was already posted.'
                : 'Stock opname approved and posted.',
            'data' => new StockOpnameResource($result['opname']),
        ], Response::HTTP_OK);

        if ($result['replayed']) {
            $response->header('Idempotent-Replay', 'true');
        }

        return $response;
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
