<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Dining;

use App\Http\Controllers\Controller;
use App\Models\DiningTable;
use App\Services\Dining\DiningMasterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DiningTableController extends Controller
{
    public function __construct(private readonly DiningMasterService $masters) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->masters->tables()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'dining_area_id' => ['required', 'integer', 'min:1'],
            'code' => ['required', 'string', 'max:24'],
            'name' => ['required', 'string', 'max:64'],
            'capacity' => ['required', 'integer', 'min:1'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        return response()->json(['data' => $this->masters->createTable($data)], Response::HTTP_CREATED);
    }

    public function update(Request $request, DiningTable $table): JsonResponse
    {
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0'],
            'dining_area_id' => ['sometimes', 'integer', 'min:1'],
            'code' => ['sometimes', 'string', 'max:24'],
            'name' => ['sometimes', 'string', 'max:64'],
            'capacity' => ['sometimes', 'integer', 'min:1'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        return response()->json(['data' => $this->masters->updateTable($table, $data)]);
    }
}
