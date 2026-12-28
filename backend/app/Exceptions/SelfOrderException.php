<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class SelfOrderException extends RuntimeException implements DomainException
{
    /**
     * @param  array<string, mixed>  $details
     */
    private function __construct(
        private readonly string $errorCode,
        string $message,
        private readonly int $status,
        private readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    public static function disabled(string $message = 'Self Order sedang tidak tersedia.'): self
    {
        return new self('self_order_disabled', $message, 403);
    }

    public static function tableNotFound(): self
    {
        return new self('table_qr_not_found', 'QR meja tidak ditemukan atau sudah tidak berlaku.', 404);
    }

    public static function requestNotFound(): self
    {
        return new self('self_order_request_not_found', 'Pesanan tidak ditemukan.', 404);
    }

    /** @param array<string, mixed> $details */
    public static function conflict(string $code, string $message, array $details = []): self
    {
        return new self($code, $message, 409, $details);
    }

    /** @param array<string, mixed> $details */
    public static function unprocessable(string $code, string $message, array $details = []): self
    {
        return new self($code, $message, 422, $details);
    }

    public function statusCode(): int
    {
        return $this->status;
    }

    public function code(): string
    {
        return $this->errorCode;
    }

    public function httpStatus(): int
    {
        return $this->status;
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
            ...$this->details,
        ], $this->status);
    }
}
