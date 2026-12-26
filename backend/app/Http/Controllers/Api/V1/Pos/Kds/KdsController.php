<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Pos\Kds;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kds\KdsAckVoidRequest;
use App\Http\Requests\Kds\KdsBumpGroupRequest;
use App\Http\Requests\Kds\KdsTicketActionRequest;
use App\Http\Requests\Kds\UpdateKdsItemStatusRequest;
use App\Http\Resources\KdsStationResource;
use App\Http\Resources\KdsTicketResource;
use App\Models\User;
use App\Services\Kds\KdsStationService;
use App\Services\Kds\KdsTicketService;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class KdsController extends Controller
{
    public function __construct(
        private readonly KdsStationService $stations,
        private readonly KdsTicketService $ticketsService,
        private readonly OutletContext $outletContext,
    ) {}

    public function stations(Request $request): JsonResponse
    {
        return response()->json([
            'data' => KdsStationResource::collection(
                $this->stations->stationsForOutlet($this->outletContext->id(), false),
            )->resolve($request),
        ]);
    }

    public function tickets(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'station_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'scope' => ['sometimes', 'string', 'in:active,history'],
            'updated_after' => ['sometimes', 'nullable', 'string'],
            'limit' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $result = $this->ticketsService->tickets($this->outletContext->id(), $filters);

        return response()->json([
            'data' => [
                'server_time' => $result['server_time'],
                'full_sync' => $result['full_sync'],
                'tickets' => KdsTicketResource::collection($result['tickets'])->resolve($request),
                'removed_ticket_ids' => $result['removed_ticket_ids'],
                'all_day_counts' => $result['all_day_counts'],
            ],
        ]);
    }

    public function expo(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'scope' => ['sometimes', 'string', 'in:active,history'],
            'updated_after' => ['sometimes', 'nullable', 'string'],
        ]);

        $result = $this->ticketsService->expo($this->outletContext->id(), $filters);
        $groups = array_map(function (array $group) use ($request): array {
            $group['tickets'] = KdsTicketResource::collection($group['tickets'])->resolve($request);

            return $group;
        }, $result['groups']);

        return response()->json([
            'data' => [
                'server_time' => $result['server_time'],
                'groups' => $groups,
            ],
        ]);
    }

    public function itemStatus(UpdateKdsItemStatusRequest $request, int $ticket, int $item): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validated();
        $model = $this->ticketsService->findTicketForOutlet($this->outletContext->id(), $ticket);
        $updated = $this->ticketsService->updateItemStatus(
            $model,
            $item,
            (string) $data['status'],
            (int) $data['expected_version'],
            $user,
        );

        return response()->json(['data' => new KdsTicketResource($updated)]);
    }

    public function ticketStatus(KdsTicketActionRequest $request, int $ticket): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validated();
        $model = $this->ticketsService->findTicketForOutlet($this->outletContext->id(), $ticket);
        $updated = $this->ticketsService->ticketAction(
            $model,
            (string) $data['action'],
            (int) $data['expected_version'],
            $user,
        );

        return response()->json(['data' => new KdsTicketResource($updated)]);
    }

    public function ackVoid(KdsAckVoidRequest $request, int $ticket, int $item): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validated();
        $model = $this->ticketsService->findTicketForOutlet($this->outletContext->id(), $ticket);
        $updated = $this->ticketsService->ackVoid(
            $model,
            $item,
            (int) $data['expected_version'],
            $user,
        );

        return response()->json(['data' => new KdsTicketResource($updated)]);
    }

    public function bumpGroup(KdsBumpGroupRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validated();
        $updated = $this->ticketsService->bumpGroup(
            $this->outletContext->id(),
            (string) $data['source_group_key'],
            $data['expected_versions'],
            $user,
        );

        return response()->json([
            'message' => 'KDS group bumped.',
            'data' => KdsTicketResource::collection($updated)->resolve($request),
        ]);
    }
}
