<?php

declare(strict_types=1);

use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\PurchasingConflictException;
use App\Models\User;
use App\Services\SupplierInvoiceService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** @var list<string> $argv */
$payload = json_decode($argv[1] ?? '', true, 512, JSON_THROW_ON_ERROR);

if (! is_array($payload)) {
    fwrite(STDERR, "Missing worker payload.\n");
    exit(2);
}

foreach ($payload['env'] as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}

$basePath = dirname(__DIR__, 2);

require $basePath.'/vendor/autoload.php';

/** @var Application $app */
$app = require $basePath.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

try {
    $result = DB::transaction(function () use ($payload): array {
        DB::statement("SET LOCAL lock_timeout = '10s'");
        DB::statement("SET LOCAL statement_timeout = '20s'");

        $actor = User::query()->findOrFail((string) $payload['actor_id']);
        $result = app(SupplierInvoiceService::class)->createPayment(
            (int) $payload['invoice_id'],
            (int) $payload['outlet_id'],
            [
                'amount' => (string) $payload['amount'],
                'payment_method' => (string) ($payload['payment_method'] ?? 'bank_transfer'),
                'payment_date' => (string) ($payload['payment_date'] ?? '2026-12-25'),
                'reference_number' => (string) ($payload['reference_number'] ?? ''),
            ],
            (string) $payload['idempotency_key'],
            $actor,
        );

        return [
            'status' => $result['replayed'] ? 200 : 201,
            'replayed' => $result['replayed'],
            'payment_id' => (int) $result['payment']->id,
            'payment_status' => $result['payment']->status,
            'invoice_status' => $result['invoice']->status,
            'paid_amount' => (string) $result['invoice']->paid_amount,
            'invoice_version' => (int) $result['invoice']->version,
        ];
    });
} catch (PurchasingConflictException $exception) {
    $result = ['status' => 409, 'code' => $exception->errorCode, 'details' => $exception->details];
} catch (IdempotencyConflictException) {
    $result = ['status' => 409, 'code' => IdempotencyConflictException::CODE];
} catch (AccessDeniedHttpException $exception) {
    $result = ['status' => 403, 'message' => $exception->getMessage()];
} catch (ConflictHttpException $exception) {
    $result = ['status' => 409, 'code' => $exception->getMessage()];
} catch (ValidationException $exception) {
    $result = ['status' => 422, 'errors' => $exception->errors()];
} catch (Throwable $exception) {
    $result = [
        'status' => 500,
        'exception' => $exception::class,
        'message' => $exception->getMessage(),
        'sql_state' => $exception instanceof QueryException ? ($exception->errorInfo[0] ?? null) : null,
    ];
}

echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
