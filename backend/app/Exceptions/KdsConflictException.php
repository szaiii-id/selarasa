<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Stable 409 for KDS station/ticket state and optimistic-lock conflicts.
 */
final class KdsConflictException extends ConflictHttpException implements DomainException
{
    public const CODE_VERSION_CONFLICT = 'version_conflict';

    public const CODE_STATION_IN_USE = 'kds_station_in_use';

    public const CODE_VOID_ACK_REQUIRED = 'void_ack_required';

    public const CODE_ITEMS_NOT_READY = 'kds_items_not_ready';

    public const CODE_INVALID_STATE = 'kds_invalid_state';

    public const CODE_RECALL_WINDOW_EXPIRED = 'kds_recall_window_expired';

    private function __construct(private readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public static function versionConflict(int $expected, int $actual, string $resource = 'kds'): self
    {
        return new self(
            self::CODE_VERSION_CONFLICT,
            "The {$resource} version is {$actual}, but the request expected {$expected}. Reload and try again."
        );
    }

    public static function stationInUse(int $routeCount): self
    {
        return new self(
            self::CODE_STATION_IN_USE,
            "KDS station is still used by {$routeCount} active route(s); detach the routes or confirm deletion first."
        );
    }

    public static function voidAckRequired(): self
    {
        return new self(
            self::CODE_VOID_ACK_REQUIRED,
            'Acknowledge all pending voided items before bumping this ticket.'
        );
    }

    public static function itemsNotReady(): self
    {
        return new self(
            self::CODE_ITEMS_NOT_READY,
            'All active items must be ready before bumping the ticket.'
        );
    }

    public static function invalidState(string $message, string $code = self::CODE_INVALID_STATE): self
    {
        return new self($code, $message);
    }

    public static function recallWindowExpired(): self
    {
        return new self(
            self::CODE_RECALL_WINDOW_EXPIRED,
            'This ticket is outside the station recall window and can no longer be recalled.'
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
