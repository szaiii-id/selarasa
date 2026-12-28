<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Pos\SelfOrder;

use App\Exceptions\NoOpenShiftException;
use App\Http\Controllers\Controller;
use App\Models\CashierShift;
use App\Models\User;
use App\Services\CashierShiftService;
use App\Services\SelfOrder\SelfOrderConfirmationService;
use App\Services\SelfOrder\SelfOrderQueueService;
use App\Services\SelfOrder\SelfOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SelfOrderController extends Controller
{
    public function __construct(
        private readonly CashierShiftService $cashierShifts,
        private readonly SelfOrderQueueService $queue,
        private readonly SelfOrderConfirmationService $confirmation,
        private readonly SelfOrderService $selfOrders,
    ) {}

    public function index(): JsonResponse
    {
        $shift = $this->activeShift();

        return response()->json($this->queue->posQueue((int) $shift->outlet_id));
    }

    public function confirm(Request $request, int $id): JsonResponse
    {
        $shift = $this->activeShift();
        $header = trim((string) $request->header('Idempotency-Key', ''));

        $result = $this->confirmation->confirm(
            $shift,
            $id,
            $request->user(),
            $header !== '' ? $header : null,
        );

        return response()->json([
            'data' => [
                'request' => $this->selfOrders->serialize($result['request']),
                'open_bill_id' => $result['open_bill_id'],
                'open_bill_round_no' => $result['open_bill_round_no'],
            ],
        ]);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $shift = $this->activeShift();
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ]);

        $result = $this->confirmation->reject(
            $shift,
            $id,
            (string) $data['reason'],
            $request->user(),
        );

        return response()->json([
            'data' => $this->selfOrders->serialize($result['request']),
        ]);
    }

    private function activeShift(): CashierShift
    {
        /** @var User $user */
        $user = request()->user();
        $shift = $this->cashierShifts->getActiveShiftForUser((string) $user->id);

        if ($shift === null) {
            throw new NoOpenShiftException;
        }

        return $shift;
    }
}
