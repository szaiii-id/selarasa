<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Printing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Printing\OpenDrawerRequest;
use App\Http\Requests\Printing\ReprintPrintJobRequest;
use App\Http\Resources\PrintJobResource;
use App\Models\PrintJob;
use App\Services\Printing\PrintJobService;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PrintJobController extends Controller
{
    public function __construct(
        private readonly PrintJobService $printing,
        private readonly OutletContext $outletContext,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', PrintJob::class);

        $filters = $request->validate([
            'document_type' => ['sometimes', 'string'],
            'status' => ['sometimes', 'string'],
            'reference_type' => ['sometimes', 'string'],
            'reference_id' => ['sometimes', 'integer'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $paginator = $this->printing->paginateJobs(
            $this->outletContext->id(),
            $filters,
            (int) ($filters['per_page'] ?? 20),
        );

        $data = array_map(
            static fn (PrintJob $job): array => (new PrintJobResource($job))->withContent(false)->resolve($request),
            $paginator->items(),
        );

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $job = $this->findJob($id);
        $this->authorize('view', $job);

        return response()->json([
            'data' => (new PrintJobResource($job))->withContent(false)->resolve($request),
        ]);
    }

    public function reprint(ReprintPrintJobRequest $request, int $id): JsonResponse
    {
        $job = $this->findJob($id);
        $this->authorize('reprint', $job);

        $data = $request->validated();
        $copy = $this->printing->reprint(
            $job,
            $this->outletContext->id(),
            $request->user(),
            (string) $data['reason'],
            $data['approval_username'] ?? null,
            $data['approval_pin'] ?? null,
            false,
        );

        return response()->json([
            'message' => 'Reprint job created.',
            'data' => new PrintJobResource($copy),
        ], 201);
    }

    public function openDrawer(OpenDrawerRequest $request, int $id): JsonResponse
    {
        $job = $this->findJob($id);
        $this->authorize('openDrawer', $job);

        $data = $request->validated();
        $drawerJob = $this->printing->openDrawer(
            $this->outletContext->id(),
            $job,
            $request->user(),
            (string) $data['reason'],
            $data['approval_username'] ?? null,
            $data['approval_pin'] ?? null,
            false,
        );

        return response()->json([
            'message' => 'Open drawer job created.',
            'data' => new PrintJobResource($drawerJob),
        ], 201);
    }

    private function findJob(int $id): PrintJob
    {
        return $this->printing->findJob($this->outletContext->id(), $id);
    }
}
