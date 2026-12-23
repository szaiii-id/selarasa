<?php

declare(strict_types=1);

namespace App\Services\Dining;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A fired round cannot be reserved because other open bills already hold the
 * remaining material. Payload names/quantities only: never WAC or value.
 */
final class OpenBillInsufficientStockException extends ConflictHttpException
{
    public const CODE = 'insufficient_available_stock';

    /**
     * @param  list<array<string, mixed>>  $shortages
     */
    private function __construct(private readonly array $shortages)
    {
        parent::__construct('Stok bahan tidak mencukupi untuk ronde ini.');
    }

    /**
     * @param  list<array<string, mixed>>  $shortages
     */
    public static function make(array $shortages): self
    {
        return new self($shortages);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function shortages(): array
    {
        return $this->shortages;
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'code' => self::CODE,
            'message' => $this->getMessage(),
            'errors' => $this->shortages,
        ], Response::HTTP_CONFLICT);
    }
}
