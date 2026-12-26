<?php

declare(strict_types=1);

use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\StockTransferConflictException;
use App\Models\User;
use App\Services\StockTransferService;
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
        $outletId = (int) $payload['outlet_id'];
        $transferId = (int) $payload['transfer_id'];

        if ($payload['mode'] === 'dispatch') {
            $result = app(StockTransferService::class)->dispatch(
                $transferId,
                $actor,
                $outletId,
                (int) $payload['expected_version'],
                (string) $payload['idempotency_key'],
            );

            return [
                'status' => 200,
                'replayed' => $result['replayed'],
                'version' => (int) $result['transfer']->version,
                'transfer_status' => $result['transfer']->status,
            ];
        }

        if ($payload['mode'] === 'receive') {
            $result = app(StockTransferService::class)->receive(
                $transferId,
                $actor,
                $outletId,
                (int) $payload['expected_version'],
                (string) $payload['idempotency_key'],
                (array) ($payload['data'] ?? []),
            );

            return [
                'status' => 200,
                'replayed' => $result['replayed'],
                'version' => (int) $result['transfer']->version,
                'transfer_status' => $result['transfer']->status,
            ];
        }

        return ['status' => 400, 'message' => 'Unknown mode.'];
    });
} catch (StockTransferConflictException $exception) {
    $result = ['status' => 409, 'code' => $exception->errorCode];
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
