<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The shift is not in a state that allows the requested reconciliation step.
 */
final class ReconciliationConflictException extends ConflictHttpException implements DomainException
{
    public const CODE_INVALID_STATE = 'invalid_reconciliation_state';

    public const CODE_REQUIRED = 'reconciliation_required';

    public const CODE_NOTE_SUBMITTED = 'variance_note_already_submitted';

    private function __construct(private readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public static function invalidState(string $state): self
    {
        return new self(self::CODE_INVALID_STATE, "The shift cannot be reconciled in its current state ({$state}).");
    }

    public static function required(): self
    {
        return new self(self::CODE_REQUIRED, 'This shift has no Z-Report yet.');
    }

    public static function noteAlreadySubmitted(): self
    {
        return new self(self::CODE_NOTE_SUBMITTED, 'The variance note has already been submitted and cannot be changed.');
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
