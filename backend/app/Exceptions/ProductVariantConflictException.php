<?php

declare(strict_types=1);

namespace App\Exceptions;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Thrown when a product variant change would break the catalog invariants:
 * exactly one default variant per product, and at least one variant for an
 * active product. Also wraps unique-index races so they answer 409 instead
 * of a 500.
 */
class ProductVariantConflictException extends ConflictHttpException implements DomainException
{
    public static function defaultAlreadyExists(): self
    {
        return new self('This product already has a default variant. Update the existing default to transfer the flag.');
    }

    public static function cannotRemoveDefault(): self
    {
        return new self('The default variant cannot be removed or deactivated. Transfer the default flag first.');
    }

    public static function cannotRemoveLastVariant(): self
    {
        return new self('An active product must keep at least one variant.');
    }

    public static function cannotDeactivateLastVariant(): self
    {
        return new self('An active product must keep at least one active variant.');
    }

    public static function cannotPromoteInactiveVariant(): self
    {
        return new self('Only an active variant can become the default variant. Activate it first.');
    }

    public static function cannotActivateWithoutActiveVariant(): self
    {
        return new self('An active product must have at least one active variant. Activate a variant first.');
    }

    public static function concurrentOutletSettingChange(): self
    {
        return new self('Another request assigned this outlet setting at the same time. Please retry.');
    }

    public static function concurrentDefaultChange(): self
    {
        return new self('Another request changed the default variant at the same time. Please retry.');
    }

    public static function concurrentSkuChange(): self
    {
        return new self('Another request used the same variant SKU at the same time. Please retry.');
    }

    public function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
