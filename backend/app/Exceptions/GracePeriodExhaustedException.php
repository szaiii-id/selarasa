<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * An overtime shift has already used its single grace-period order.
 */
final class GracePeriodExhaustedException extends ConflictHttpException implements DomainException
{
    public const CODE = 'grace_period_exhausted';

    public function __construct()
    {
        parent::__construct('Shift time has ended. This shift has already used its final grace-period transaction.');
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'code' => self::CODE,
            'message' => $this->getMessage(),
        ], Response::HTTP_CONFLICT);
    }

    public function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
