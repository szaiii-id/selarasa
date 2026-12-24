<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\Outlet;
use App\Models\UserOutlet;
use App\Services\OutletAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class MeController extends Controller
{
    public function __construct(
        protected OutletAccessService $access,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $accessible = $this->access->accessibleOutletIds($user, $user->roleValue() !== 'admin');
        $outlets = Outlet::query()->whereIn('id', $accessible)->orderBy('code')->get();

        $accessibleOutlets = $outlets->map(function (Outlet $outlet) use ($user) {
            /** @var UserOutlet|null $assignment */
            $assignment = $user->userOutlets()->where('outlet_id', $outlet->id)->first();

            return [
                'id' => $outlet->id,
                'code' => $outlet->code,
                'name' => $outlet->name,
                'timezone' => $outlet->timezone,
                'is_active' => $outlet->is_active,
                'is_primary' => (bool) ($assignment !== null ? $assignment->is_primary : ($user->roleValue() === 'admin' && $outlet->code === Outlet::DEFAULT_CODE)),
            ];
        })->values()->all();

        return response()->json([
            'message' => 'User retrieved successfully.',
            'data' => [
                'user' => new UserResource($user),
                'accessible_outlets' => $accessibleOutlets,
                'default_outlet_id' => $this->access->defaultOutletId($user),
            ],
        ], Response::HTTP_OK);
    }
}
