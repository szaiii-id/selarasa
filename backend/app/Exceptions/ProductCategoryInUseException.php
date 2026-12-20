<?php

declare(strict_types=1);

namespace App\Exceptions;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Thrown when a product category cannot be deleted because subcategories
 * or products still reference it. The API answers 409 instead of letting
 * a foreign-key error surface as a 500.
 */
class ProductCategoryInUseException extends ConflictHttpException implements DomainException
{
    public static function hasChildren(string $name): self
    {
        return new self(
            "Category {$name} still has subcategories. Move or delete them first."
        );
    }

    public static function hasProducts(string $name): self
    {
        return new self(
            "Category {$name} is still used by products. Reassign or delete them first."
        );
    }

    public function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
