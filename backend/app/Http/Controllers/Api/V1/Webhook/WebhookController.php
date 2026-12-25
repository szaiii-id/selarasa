<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Webhook;

use App\Exceptions\PaymentWebhookException;
use App\Http\Controllers\Controller;
use App\Services\Payment\PaymentWebhookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Public payment provider webhook endpoints (PRD-SR-PAY-003 §6).
 *
 * No Sanctum/session/CSRF middleware; authentication is signature-based and
 * handled by the gateway adapter for the resolved credential profile.
 */
class WebhookController extends Controller
{
    public function __construct(
        private readonly PaymentWebhookService $webhooks,
    ) {}

    public function receive(Request $request, string $provider): JsonResponse
    {
        return $this->handle($request, $provider, null);
    }

    public function receiveWithProfile(Request $request, string $provider, string $profile): JsonResponse
    {
        return $this->handle($request, $provider, $profile);
    }

    private function handle(Request $request, string $provider, ?string $profile): JsonResponse
    {
        try {
            $this->webhooks->process($request, $provider, $profile);
        } catch (PaymentWebhookException $e) {
            return response()->json(['message' => $e->getMessage()], $e->statusCode());
        }

        return response()->json(['received' => true], 200);
    }
}
