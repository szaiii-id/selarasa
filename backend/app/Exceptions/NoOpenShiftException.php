<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A POS request needs an open cashier shift: it is the only source of the
 * outlet, and there is deliberately no fallback to the configured default.
 */
final class NoOpenShiftException extends ConflictHttpException implements DomainException
{
    public const CODE = 'no_open_shift';

    public function __construct()
    {
        parent::__construct('No open shift session. Open a shift before using the POS.');
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => self::CODE,
        ], Response::HTTP_CONFLICT);
    }

    public function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
