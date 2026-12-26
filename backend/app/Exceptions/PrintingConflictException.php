<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Stable 409 for printing configuration and job state conflicts.
 */
final class PrintingConflictException extends ConflictHttpException implements DomainException
{
    public const CODE_VERSION_CONFLICT = 'version_conflict';

    public const CODE_PRINTER_IN_USE = 'printer_in_use';

    public const CODE_INVALID_STATE = 'printing_invalid_state';

    private function __construct(private readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public static function versionConflict(int $expected, int $actual, string $resource = 'printing'): self
    {
        return new self(
            self::CODE_VERSION_CONFLICT,
            "The {$resource} version is {$actual}, but the request expected {$expected}. Reload and try again."
        );
    }

    public static function printerInUse(): self
    {
        return new self(
            self::CODE_PRINTER_IN_USE,
            'Printer is still used by station routing; deactivate it or reassign the routes first.'
        );
    }

    public static function invalidState(string $message, string $code = self::CODE_INVALID_STATE): self
    {
        return new self($code, $message);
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
