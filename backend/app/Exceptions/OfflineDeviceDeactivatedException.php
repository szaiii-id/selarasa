<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A deactivated POS device may not sync normal outbox orders; the outbox
 * stays intact on the device until an admin override is used.
 */
final class OfflineDeviceDeactivatedException extends HttpException implements DomainException
{
    public const CODE = 'device_deactivated';

    public function __construct()
    {
        parent::__construct(
            Response::HTTP_FORBIDDEN,
            'This POS device has been deactivated. Normal sync is kept in the outbox until an admin uploads it with an override reason.',
        );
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
