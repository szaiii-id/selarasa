<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Ops;

use App\Http\Controllers\Controller;
use App\Services\Ops\OpsHealthService;
use Illuminate\Http\JsonResponse;

/**
 * Internal platform health summary for admin-only monitoring
 * (PRD-SR-OPS-001). No outlet context is required.
 */
class OpsHealthController extends Controller
{
    public function __construct(
        private readonly OpsHealthService $health,
    ) {}

    public function __invoke(): JsonResponse
    {
        $result = $this->health->check();

        return response()->json($result, $result['healthy'] ? 200 : 503);
    }
}
