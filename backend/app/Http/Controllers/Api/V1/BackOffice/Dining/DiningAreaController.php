<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Dining;

use App\Http\Controllers\Controller;
use App\Models\DiningArea;
use App\Services\Dining\DiningMasterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DiningAreaController extends Controller
{
    public function __construct(private readonly DiningMasterService $masters) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->masters->areas()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:64'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        return response()->json(['data' => $this->masters->createArea($data)], Response::HTTP_CREATED);
    }

    public function update(Request $request, DiningArea $area): JsonResponse
    {
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0'],
            'name' => ['sometimes', 'string', 'max:64'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        return response()->json(['data' => $this->masters->updateArea($area, $data)]);
    }
}
