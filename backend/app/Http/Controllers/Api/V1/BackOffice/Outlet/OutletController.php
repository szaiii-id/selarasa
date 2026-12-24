<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\BackOffice\Outlet;

use App\Http\Controllers\Controller;
use App\Http\Requests\Outlet\StoreOutletRequest;
use App\Http\Requests\Outlet\UpdateOutletRequest;
use App\Http\Resources\OutletResource;
use App\Models\Outlet;
use App\Services\OutletService;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

class OutletController extends Controller
{
    public function __construct(
        protected OutletService $outletService,
        protected OutletContext $outletContext,
    ) {}

    public function index(): AnonymousResourceCollection
    {
        $outlets = Outlet::query()->orderBy('code')->get();

        return OutletResource::collection($outlets);
    }

    public function show(Outlet $outlet): JsonResponse
    {
        return response()->json([
            'message' => 'Outlet retrieved successfully.',
            'data' => OutletResource::make($outlet),
        ], Response::HTTP_OK);
    }

    public function store(StoreOutletRequest $request): JsonResponse
    {
        $this->authorize('create', Outlet::class);

        $outlet = $this->outletService->create($request->validated(), $request->user());

        return response()->json([
            'message' => 'Outlet created successfully.',
            'data' => OutletResource::make($outlet),
        ], Response::HTTP_CREATED);
    }

    public function update(UpdateOutletRequest $request, Outlet $outlet): JsonResponse
    {
        $this->authorize('update', $outlet);

        $updated = $this->outletService->update(
            $outlet,
            $request->validated(),
            (int) $request->validated('expected_version'),
            $request->user(),
        );

        return response()->json([
            'message' => 'Outlet updated successfully.',
            'data' => OutletResource::make($updated),
        ], Response::HTTP_OK);
    }
}
