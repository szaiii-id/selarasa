<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Payment;

use App\Http\Controllers\Controller;
use App\Http\Requests\Payment\CancelPaymentLinkRequest;
use App\Http\Requests\Payment\ReissuePaymentLinkRequest;
use App\Http\Requests\Payment\StorePaymentLinkRequest;
use App\Http\Resources\PaymentLinkResource;
use App\Models\PaymentChannelEvent;
use App\Models\PaymentLink;
use App\Services\Payment\PaymentLinkService;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PaymentLinkController extends Controller
{
    public function __construct(
        protected readonly PaymentLinkService $links,
        protected readonly OutletContext $outletContext,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['sometimes', 'nullable', 'string', 'in:active,paid,expired,cancelled'],
            'order_id' => ['sometimes', 'integer', 'min:1'],
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);
        $query = PaymentLink::query()
            ->where('outlet_id', $this->outletContext->id())
            ->with(['order.items', 'outlet', 'intents'])
            ->orderByDesc('id');

        if ($request->filled('status')) {
            $query->where('status', (string) $request->query('status'));
        }

        if ($request->filled('order_id')) {
            $query->where('order_id', (int) $request->query('order_id'));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->query('search'));

            if ($search !== '') {
                $query->where(function ($inner) use ($search): void {
                    $inner->where('customer_label', 'ilike', '%'.$search.'%')
                        ->orWhereHas('order', fn ($order) => $order->where('order_number', 'ilike', '%'.$search.'%'));
                });
            }
        }

        $paginator = $query->paginate($perPage);

        return response()->json([
            'data' => PaymentLinkResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function store(StorePaymentLinkRequest $request): JsonResponse
    {
        $result = $this->links->create(
            $this->outletContext->id(),
            $request->validated(),
            $request->user(),
        );
        $data = (new PaymentLinkResource($result['link']))->toArray($request);

        if ($result['token'] !== null) {
            $data['token'] = $result['token'];
            $data['public_url'] = $result['public_url'];
            $data['url'] = $result['public_url'];
        }

        $response = response()->json(['data' => $data], Response::HTTP_CREATED);

        if ($result['replayed']) {
            $response->header('Idempotent-Replay', 'true');
        }

        return $response;
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $link = $this->links->lazyExpire($this->findLink($id));

        return response()->json([
            'data' => new PaymentLinkResource($link->load(['order.items', 'outlet', 'intents', 'events'])),
        ]);
    }

    public function cancel(CancelPaymentLinkRequest $request, int $id): JsonResponse
    {
        $link = $this->links->cancel(
            $this->outletContext->id(),
            $id,
            $request->validated('reason'),
            $request->user(),
        );

        return response()->json([
            'message' => 'Payment link cancelled.',
            'data' => new PaymentLinkResource($link->load(['order.items', 'outlet', 'intents', 'events'])),
        ]);
    }

    public function reissue(ReissuePaymentLinkRequest $request, int $id): JsonResponse
    {
        $result = $this->links->reissue(
            $this->outletContext->id(),
            $id,
            $request->validated(),
            $request->user(),
        );
        $data = (new PaymentLinkResource($result['link']))->toArray($request);
        $data['token'] = $result['token'];
        $data['public_url'] = $result['public_url'];
        $data['url'] = $result['public_url'];

        return response()->json(['data' => $data], Response::HTTP_CREATED);
    }

    public function events(int $id): JsonResponse
    {
        $link = $this->findLink($id);
        $events = PaymentChannelEvent::query()
            ->where('outlet_id', $this->outletContext->id())
            ->where('payment_link_id', $link->id)
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => $events->map(static fn (PaymentChannelEvent $event): array => [
                'id' => $event->id,
                'event_type' => $event->event_type,
                'payment_intent_id' => $event->payment_intent_id,
                'order_id' => $event->order_id,
                'actor_id' => $event->actor_id,
                'payload' => $event->payload,
                'created_at' => $event->created_at->toIso8601String(),
            ])->all(),
        ]);
    }

    public function channels(): JsonResponse
    {
        $catalog = $this->links->channelCatalog();
        $enabled = array_keys(array_filter($catalog, static fn (array $entry): bool => (bool) $entry['enabled']));

        return response()->json([
            'data' => $catalog,
            'meta' => [
                'enabled_channels' => $enabled,
            ],
        ]);
    }

    private function findLink(int $id): PaymentLink
    {
        $link = PaymentLink::query()
            ->where('outlet_id', $this->outletContext->id())
            ->whereKey($id)
            ->first();

        if (! $link instanceof PaymentLink) {
            abort(404, 'payment_link_not_found');
        }

        return $link;
    }
}
