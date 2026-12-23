<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Dining;

use App\Http\Controllers\Controller;
use App\Services\Dining\DiningSettingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DiningSettingController extends Controller
{
    public function __construct(private readonly DiningSettingService $settings) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->settings->show()]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0'],
            'enforce_stock_soft_check' => ['required', 'boolean'],
            'require_pin_for_reprint' => ['required', 'boolean'],
            'allow_hold_without_table' => ['required', 'boolean'],
        ]);

        return response()->json([
            'data' => $this->settings->update((int) $data['expected_version'], $data, $request->user()),
        ]);
    }
}
