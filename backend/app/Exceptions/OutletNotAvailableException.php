<?php

declare(strict_types=1);

namespace App\Exceptions;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * The outlet configured for the current scope is missing or inactive, so
 * outlet-scoped work cannot continue.
 */
class OutletNotAvailableException extends ServiceUnavailableHttpException implements DomainException
{
    public static function missing(string $code): self
    {
        return new self(null, "The configured outlet [{$code}] does not exist.");
    }

    public static function inactive(string $code): self
    {
        return new self(null, "The configured outlet [{$code}] is inactive.");
    }

    /**
     * An outlet id referenced by stored data no longer resolves.
     */
    public static function missingId(int $id): self
    {
        return new self(null, "The outlet [{$id}] referenced by this data does not exist.");
    }

    public function statusCode(): int
    {
        return Response::HTTP_SERVICE_UNAVAILABLE;
    }
}
