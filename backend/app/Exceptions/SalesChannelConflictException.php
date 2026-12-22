<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Business rule conflicts on sales channels, rendered as HTTP 409.
 */
final class SalesChannelConflictException extends RuntimeException implements DomainException
{
    public static function cannotDeleteDefault(string $name): self
    {
        return new self(
            "The default sales channel \"{$name}\" cannot be deleted; it is the system anchor."
        );
    }

    public static function cannotDeactivateDefault(string $name): self
    {
        return new self(
            "The default sales channel \"{$name}\" cannot be deactivated."
        );
    }

    public static function cannotDeactivateDefaultOutletConfig(string $name): self
    {
        return new self(
            "The outlet configuration of the default sales channel \"{$name}\" cannot be deactivated."
        );
    }

    public static function inUse(string $name): self
    {
        return new self(
            "The sales channel \"{$name}\" is still used by channel prices or bulk pricing logs and cannot be deleted. Deactivate it instead."
        );
    }

    public function statusCode(): int
    {
        return 409;
    }
}
