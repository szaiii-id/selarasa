<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\SelfOrder;

use App\Http\Controllers\Controller;
use App\Http\Requests\SelfOrder\UpdateSelfOrderSettingRequest;
use App\Http\Resources\SelfOrderSettingResource;
use App\Models\User;
use App\Services\SelfOrder\SelfOrderQueueService;
use App\Services\SelfOrder\SelfOrderSettingService;
use App\Services\SelfOrder\TableQrService;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SelfOrderController extends Controller
{
    public function __construct(
        private readonly OutletContext $outletContext,
        private readonly TableQrService $tableQr,
        private readonly SelfOrderSettingService $settings,
        private readonly SelfOrderQueueService $queue,
    ) {}

    public function tables(): JsonResponse
    {
        return response()->json([
            'data' => $this->tableQr->tables($this->outletContext->id()),
        ]);
    }

    public function generateQr(int $table): JsonResponse
    {
        /** @var User $user */
        $user = request()->user();
        $result = $this->tableQr->generate($this->outletContext->id(), $table, $user);

        return response()->json([
            'data' => [
                'table_id' => $table,
                'token' => $result['token'],
                'public_url' => $result['public_url'],
                'issued_at' => $result['model']->created_at?->toIso8601String(),
            ],
        ], Response::HTTP_CREATED);
    }

    public function revokeQr(Request $request, int $table): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);
        /** @var User $user */
        $user = $request->user();
        $token = $this->tableQr->revoke(
            $this->outletContext->id(),
            $table,
            isset($data['reason']) ? (string) $data['reason'] : null,
            $user,
        );

        return response()->json([
            'data' => [
                'table_id' => $table,
                'qr_status' => 'revoked',
                'revoked_at' => $token->revoked_at?->toIso8601String(),
            ],
        ]);
    }

    public function showSettings(): JsonResponse
    {
        $setting = $this->settings->show($this->outletContext->id());

        return response()->json(['data' => new SelfOrderSettingResource($setting)]);
    }

    public function updateSettings(UpdateSelfOrderSettingRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $setting = $this->settings->update(
            $this->outletContext->id(),
            (int) $request->validated('expected_version'),
            $request->validated(),
            $user,
        );

        return response()->json([
            'message' => 'Self Order settings updated successfully.',
            'data' => new SelfOrderSettingResource($setting),
        ]);
    }

    public function requests(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', 'string', 'in:pending_confirmation,confirmed,rejected,expired,cancelled'],
            'table_id' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);
        $paginator = $this->queue->paginateForOutlet(
            $this->outletContext->id(),
            $filters,
            (int) ($filters['per_page'] ?? 15),
        );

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
}
