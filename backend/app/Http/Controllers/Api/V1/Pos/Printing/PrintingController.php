<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Pos\Printing;

use App\Exceptions\NoOpenShiftException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Printing\OpenDrawerRequest;
use App\Http\Requests\Printing\RecordPrintJobResultRequest;
use App\Http\Requests\Printing\ReprintPrintJobRequest;
use App\Http\Requests\Printing\StorePrintJobRequest;
use App\Http\Resources\OutletPrinterResource;
use App\Http\Resources\PrintJobResource;
use App\Http\Resources\PrintStationRouteResource;
use App\Models\CashierShift;
use App\Models\PrintJob;
use App\Models\User;
use App\Services\CashierShiftService;
use App\Services\OutletAccessService;
use App\Services\Printing\PrintJobService;
use App\Support\IdempotencyKey;
use App\Support\OutletContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PrintingController extends Controller
{
    public function __construct(
        private readonly PrintJobService $printing,
        private readonly CashierShiftService $shifts,
        private readonly OutletAccessService $outletAccess,
        private readonly OutletContext $outletContext,
    ) {}

    public function config(Request $request): JsonResponse
    {
        $outletId = $this->outletContext->id();

        return response()->json([
            'data' => [
                'outlet_id' => $outletId,
                'printers' => OutletPrinterResource::collection(
                    $this->printing->printersForOutlet($outletId, false),
                )->resolve($request),
                'routes' => PrintStationRouteResource::collection(
                    $this->printing->routesForOutlet($outletId, false),
                )->resolve($request),
                'require_pin_for_reprint' => $this->printing->requirePinForReprint($outletId),
                'blind_close_enabled' => $this->printing->isBlindCloseEnabled($outletId),
                'max_bytes' => PrintJob::MAX_BYTES,
            ],
        ]);
    }

    public function store(StorePrintJobRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validated();
        $documentType = (string) $data['document_type'];

        if ($documentType === PrintJob::TYPE_SHIFT_REPORT && isset($data['shift_id'])) {
            $shift = $this->shifts->findShift((int) $data['shift_id']);
            $this->authorize('viewZReport', $shift);
        } else {
            $shift = $this->shifts->getActiveShiftForUser((string) $user->id);

            if ($shift === null) {
                throw new NoOpenShiftException;
            }
        }

        $key = IdempotencyKey::normalize((string) $request->header('Idempotency-Key', ''));
        $jobs = $this->printing->createPosJobs($shift, $user, $data, $key);
        $replayed = $jobs->isNotEmpty()
            && $jobs->every(static fn (PrintJob $job): bool => ! $job->wasRecentlyCreated);

        $payload = $jobs->map(
            static fn (PrintJob $job): array => (new PrintJobResource($job))->resolve($request),
        )->all();

        $response = response()->json(['data' => $payload], Response::HTTP_CREATED);

        if ($replayed) {
            $response->header('Idempotent-Replay', 'true');
        }

        return $response;
    }

    public function result(RecordPrintJobResultRequest $request, int $id): JsonResponse
    {
        $job = PrintJob::query()->findOrFail($id);
        $this->authorize('reportResult', $job);

        $data = $request->validated();
        $updated = $this->printing->recordResult(
            $job,
            (string) $data['status'],
            $data['error_code'] ?? null,
            $data['error_message'] ?? null,
            $request->user(),
        );

        return response()->json([
            'data' => (new PrintJobResource($updated))->withContent(false)->resolve($request),
        ]);
    }

    public function reprint(ReprintPrintJobRequest $request, int $id): JsonResponse
    {
        $job = $this->findAccessibleJob($request->user(), $id);
        $data = $request->validated();
        $copy = $this->printing->reprint(
            $job,
            (int) $job->outlet_id,
            $request->user(),
            (string) $data['reason'],
            $data['approval_username'] ?? null,
            $data['approval_pin'] ?? null,
            true,
        );

        return response()->json([
            'message' => 'Reprint job created.',
            'data' => new PrintJobResource($copy),
        ], Response::HTTP_CREATED);
    }

    public function openDrawer(OpenDrawerRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $shift = $this->shifts->getActiveShiftForUser((string) $user->id);

        if ($shift === null) {
            throw new NoOpenShiftException;
        }

        $data = $request->validated();
        $source = null;

        if (isset($data['source_job_id'])) {
            $source = PrintJob::query()
                ->where('outlet_id', $shift->outlet_id)
                ->findOrFail((int) $data['source_job_id']);
        }

        $job = $this->printing->openDrawer(
            (int) $shift->outlet_id,
            $source,
            $user,
            (string) $data['reason'],
            $data['approval_username'] ?? null,
            $data['approval_pin'] ?? null,
            true,
        );

        return response()->json([
            'message' => 'Open drawer job created.',
            'data' => new PrintJobResource($job),
        ], Response::HTTP_CREATED);
    }

    public function openDrawerForJob(OpenDrawerRequest $request, int $id): JsonResponse
    {
        $job = $this->findAccessibleJob($request->user(), $id);
        $data = $request->validated();
        $drawerJob = $this->printing->openDrawer(
            (int) $job->outlet_id,
            $job,
            $request->user(),
            (string) $data['reason'],
            $data['approval_username'] ?? null,
            $data['approval_pin'] ?? null,
            true,
        );

        return response()->json([
            'message' => 'Open drawer job created.',
            'data' => new PrintJobResource($drawerJob),
        ], Response::HTTP_CREATED);
    }

    private function findAccessibleJob(User $user, int $id): PrintJob
    {
        $job = PrintJob::query()->find($id);

        if ($job === null) {
            throw (new ModelNotFoundException)->setModel(PrintJob::class, [$id]);
        }

        if ((string) $job->requested_by === (string) $user->id) {
            return $job;
        }

        $shift = $this->shifts->getActiveShiftForUser((string) $user->id);

        if ($shift instanceof CashierShift && (int) $shift->outlet_id === (int) $job->outlet_id) {
            return $job;
        }

        if (in_array($user->roleValue(), ['admin', 'manager'], true)
            && $this->outletAccess->hasAccess($user, (int) $job->outlet_id, false)) {
            return $job;
        }

        throw (new ModelNotFoundException)->setModel(PrintJob::class, [$id]);
    }
}
