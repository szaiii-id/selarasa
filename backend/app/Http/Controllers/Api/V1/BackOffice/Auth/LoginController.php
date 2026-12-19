<?php

namespace App\Http\Controllers\Api\V1\BackOffice\Auth;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Http\Resources\UserResource;
use App\Services\AuthService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class LoginController extends Controller
{
    /**
     * Define roles explicitly allowed to access the Back Office application.
     * Cashier and unauthorized roles are strictly prohibited.
     */
    private const ALLOWED_ROLES = [
        Role::Admin,
        Role::Manager,
        Role::Inventory,
    ];

    /**
     * Inject the Auth Service to handle business logic.
     */
    public function __construct(protected AuthService $authService) {}

    /**
     * Handle the incoming Back-Office login request.
     * Using __invoke because this controller handles a single action.
     */
    public function __invoke(LoginRequest $request): JsonResponse
    {
        $user = $this->authService->validateCredentials(
            $request->validated(),
            self::ALLOWED_ROLES
        );

        $this->authService->createSession($user);

        return response()->json([
            'message' => 'Login Successful.',
            'data' => [
                'user' => new UserResource($user),
            ],
        ], Response::HTTP_OK);
    }
}
