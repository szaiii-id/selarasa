<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Stable 409 for offline sync conflicts that must keep the outbox on the
 * device (PRD-SR-OFF-001).
 */
final class OfflineSyncConflictException extends ConflictHttpException implements DomainException
{
    public const CODE_OUTLET_INACTIVE = 'outlet_inactive';

    public const CODE_STOCK_STILL_UNAVAILABLE = 'stock_still_unavailable';

    public const CODE_ISSUE_NOT_DEFERRED = 'issue_not_deferred';

    public const CODE_ISSUE_ALREADY_RESOLVED = 'issue_already_resolved';

    public const CODE_OUTLET_CONTEXT_MISMATCH = 'outlet_context_mismatch';

    private function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    public static function outletInactive(int $outletId): self
    {
        return new self(
            self::CODE_OUTLET_INACTIVE,
            "Outlet #{$outletId} is inactive. Normal sync is kept in the outbox until an admin uploads it with an override reason.",
            ['outlet_id' => $outletId],
        );
    }

    public static function stockStillUnavailable(string $reason, array $details = []): self
    {
        return new self(self::CODE_STOCK_STILL_UNAVAILABLE, $reason, $details);
    }

    public static function issueNotDeferred(int $issueId): self
    {
        return new self(
            self::CODE_ISSUE_NOT_DEFERRED,
            "Offline sync issue #{$issueId} is not a deferred stock deduction issue.",
            ['issue_id' => $issueId],
        );
    }

    public static function issueAlreadyResolved(int $issueId): self
    {
        return new self(
            self::CODE_ISSUE_ALREADY_RESOLVED,
            "Offline sync issue #{$issueId} has already been resolved.",
            ['issue_id' => $issueId],
        );
    }

    public static function outletContextMismatch(int $outletId): self
    {
        return new self(
            self::CODE_OUTLET_CONTEXT_MISMATCH,
            "The active outlet ({$outletId}) does not own this offline sync record.",
            ['outlet_id' => $outletId],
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
            'details' => $this->details,
        ], Response::HTTP_CONFLICT);
    }

    public function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
