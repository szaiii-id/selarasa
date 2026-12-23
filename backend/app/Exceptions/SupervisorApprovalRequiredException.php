<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * A supervisor (admin/manager) credential is required for this action.
 */
final class SupervisorApprovalRequiredException extends AccessDeniedHttpException implements DomainException
{
    public const CODE = 'supervisor_approval_required';

    public static function make(): self
    {
        return new self('Supervisor approval is required for this action.');
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'code' => self::CODE,
            'message' => $this->getMessage(),
        ], Response::HTTP_FORBIDDEN);
    }

    public function statusCode(): int
    {
        return Response::HTTP_FORBIDDEN;
    }
}
