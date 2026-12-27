<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PublicPay;

use App\Http\Controllers\Controller;
use App\Http\Requests\Payment\InitiatePublicPaymentIntentRequest;
use App\Http\Resources\PublicPaymentIntentResource;
use App\Http\Resources\PublicPaymentLinkResource;
use App\Models\PaymentIntent;
use App\Models\PaymentLink;
use App\Services\Payment\PaymentLinkService;
use App\Services\Payment\RemotePaymentIntentService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Public /pay/:token API. Token possession authorizes only this payment link;
 * no staff session or Sanctum cookie is required.
 */
class PublicPaymentLinkController extends Controller
{
    public function __construct(
        private readonly PaymentLinkService $links,
        private readonly RemotePaymentIntentService $intents,
    ) {}

    public function show(string $token): JsonResponse
    {
        $link = $this->links->findByToken($token);
        $link = $this->links->lazyExpire($link);
        $link->load(['outlet', 'order']);
        $activeIntent = $this->activeIntent($link);

        return response()->json([
            'data' => new PublicPaymentLinkResource(
                $link,
                $this->links->availableChannelsForLink($link),
                $this->links->visibleAllowedChannels($link),
                $activeIntent,
            ),
        ]);
    }

    public function initiate(InitiatePublicPaymentIntentRequest $request, string $token): JsonResponse
    {
        $link = $this->links->findByToken($token);
        $link = $this->links->lazyExpire($link);
        $result = $this->intents->initiate(
            $link,
            (string) $request->validated('channel'),
            $request->validated('provider') !== null ? (string) $request->validated('provider') : null,
            (string) $request->validated('idempotency_key'),
            $this->returnUrl($token),
        );

        $response = response()->json([
            'data' => new PublicPaymentIntentResource($result['intent']),
        ], Response::HTTP_CREATED);

        if ($result['replayed']) {
            $response->header('Idempotent-Replay', 'true');
        }

        return $response;
    }

    public function intent(string $token, string $uuid): JsonResponse
    {
        $link = $this->links->findByToken($token);
        $link = $this->links->lazyExpire($link);
        $intent = $this->intents->show($link, $uuid);

        return response()->json(['data' => new PublicPaymentIntentResource($intent)]);
    }

    public function refresh(string $token, string $uuid): JsonResponse
    {
        $link = $this->links->findByToken($token);
        $intent = $this->intents->refresh($link, $uuid);

        return response()->json(['data' => new PublicPaymentIntentResource($intent)]);
    }

    public function cancel(string $token, string $uuid): JsonResponse
    {
        $link = $this->links->findByToken($token);
        $intent = $this->intents->cancel($link, $uuid);

        return response()->json(['data' => new PublicPaymentIntentResource($intent)]);
    }

    private function activeIntent(PaymentLink $link): ?PaymentIntent
    {
        return PaymentIntent::query()
            ->where('payment_link_id', $link->id)
            ->whereIn('status', [PaymentIntent::STATUS_PENDING, PaymentIntent::STATUS_PENDING_REVIEW])
            ->orderByDesc('id')
            ->first();
    }

    private function returnUrl(string $token): string
    {
        $base = (string) config('payments.channels.link_public_base_url', '');

        if (trim($base) === '') {
            $base = (string) config('app.frontend_pos_url', config('app.url', 'http://localhost'));
        }

        return rtrim(trim($base), '/').'/pay/'.rawurlencode($token).'?status=return';
    }
}
