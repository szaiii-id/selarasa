<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The catalog, channel configuration or quoted total changed before checkout.
 */
final class OrderCatalogChangedException extends ConflictHttpException implements DomainException
{
    public const CODE = 'catalog_changed';

    /**
     * @param  list<array<string, mixed>>  $changes
     */
    private function __construct(private readonly array $changes)
    {
        parent::__construct('Harga atau ketersediaan menu telah berubah. Silakan periksa kembali keranjang.');
    }

    /**
     * @param  list<array<string, mixed>>  $changes
     */
    public static function withChanges(array $changes): self
    {
        return new self($changes);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function changes(): array
    {
        return $this->changes;
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'code' => self::CODE,
            'message' => $this->getMessage(),
            'changes' => $this->changes,
        ], Response::HTTP_CONFLICT);
    }

    public function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
