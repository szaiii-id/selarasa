<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Pos\Shift;

use App\Http\Controllers\Controller;
use App\Http\Resources\ShiftResource;
use App\Services\ShiftService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ShiftController extends Controller
{
    public function __construct(
        protected ShiftService $shiftService,
    ) {}

    public function active(Request $request): AnonymousResourceCollection
    {
        $outletId = $request->query('outlet_id');

        $shifts = $this->shiftService->getActiveShifts(
            $outletId !== null ? (int) $outletId : null
        );

        return ShiftResource::collection($shifts);
    }
}
