<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A void was rejected: the order is already voided or the client's
 * expected_version no longer matches the stored row.
 */
final class OrderVoidConflictException extends ConflictHttpException implements DomainException
{
    public const CODE_ALREADY_VOIDED = 'already_voided';

    public const CODE_VERSION_CONFLICT = 'version_conflict';

    private function __construct(private readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public static function alreadyVoided(): self
    {
        return new self(self::CODE_ALREADY_VOIDED, 'This order has already been voided.');
    }

    public static function versionConflict(int $expected, int $actual): self
    {
        return new self(
            self::CODE_VERSION_CONFLICT,
            "The order version is {$actual}, but the request expected {$expected}. Reload the order and try again."
        );
    }

    public function code(): string
    {
        return $this->errorCode;
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
        ], Response::HTTP_CONFLICT);
    }

    public function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
