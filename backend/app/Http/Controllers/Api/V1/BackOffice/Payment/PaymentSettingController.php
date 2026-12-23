<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Payment;

use App\Http\Controllers\Controller;
use App\Http\Requests\Payment\UpdatePaymentSettingRequest;
use App\Http\Resources\OutletPaymentSettingResource;
use App\Models\OutletPaymentSetting;
use App\Services\Shift\PaymentSettingService;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;

class PaymentSettingController extends Controller
{
    public function __construct(
        private readonly PaymentSettingService $settings,
        private readonly OutletContext $outletContext,
    ) {}

    public function show(): JsonResponse
    {
        $this->authorize('viewAny', OutletPaymentSetting::class);

        return response()->json([
            'data' => new OutletPaymentSettingResource($this->settings->forOutlet($this->outletContext->id())),
        ]);
    }

    public function update(UpdatePaymentSettingRequest $request): JsonResponse
    {
        $setting = $this->settings->forOutlet($this->outletContext->id());
        $this->authorize('update', $setting);

        $updated = $this->settings->update(
            $this->outletContext->id(),
            (int) $request->validated('expected_version'),
            $request->validated(),
            $request->user(),
        );

        return response()->json([
            'message' => 'Payment settings updated.',
            'data' => new OutletPaymentSettingResource($updated),
        ]);
    }
}
