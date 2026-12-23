<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A cash movement cannot be reversed (already reversed, or it is itself a
 * reversal).
 */
final class CashMovementReversalException extends ConflictHttpException implements DomainException
{
    public const CODE_ALREADY_REVERSED = 'already_reversed';

    public const CODE_CANNOT_REVERSE_REVERSAL = 'cannot_reverse_reversal';

    private function __construct(private readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public static function alreadyReversed(): self
    {
        return new self(self::CODE_ALREADY_REVERSED, 'This cash movement has already been reversed.');
    }

    public static function cannotReverseReversal(): self
    {
        return new self(self::CODE_CANNOT_REVERSE_REVERSAL, 'A reversal entry cannot be reversed; record a new cash movement instead.');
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
