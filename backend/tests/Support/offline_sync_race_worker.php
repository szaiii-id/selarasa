<?php

declare(strict_types=1);

use App\Exceptions\DomainException;
use App\Models\User;
use App\Services\OfflineOrderSyncService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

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
        $service = app(OfflineOrderSyncService::class);

        if ($payload['action'] === 'sync') {
            $response = $service->syncOrders($payload['request'], $actor);

            return [
                'status' => 200,
                'results' => $response['results'],
            ];
        }

        $retry = $service->retryStockDeduction(
            (int) $payload['outlet_id'],
            (int) $payload['issue_id'],
            $actor,
        );

        return [
            'status' => 200,
            'inventory_deduction_status' => (string) $retry['order']->inventory_deduction_status,
            'sync_review_status' => (string) $retry['order']->sync_review_status,
            'issue_status' => (string) $retry['issue']->status,
            'replayed' => (bool) $retry['replayed'],
        ];
    });
} catch (DomainException $exception) {
    $status = method_exists($exception, 'statusCode') ? $exception->statusCode() : 409;
    $result = [
        'status' => $status,
        'exception' => $exception::class,
        'message' => $exception->getMessage(),
        'code' => method_exists($exception, 'code') ? $exception->code() : null,
    ];
} catch (HttpExceptionInterface $exception) {
    $result = [
        'status' => $exception->getStatusCode(),
        'exception' => $exception::class,
        'message' => $exception->getMessage(),
    ];
} catch (QueryException $exception) {
    $result = [
        'status' => 500,
        'exception' => $exception::class,
        'message' => $exception->getMessage(),
        'sql_state' => $exception->errorInfo[0] ?? $exception->getCode(),
    ];
} catch (Throwable $exception) {
    $result = [
        'status' => 500,
        'exception' => $exception::class,
        'message' => $exception->getMessage(),
    ];
}

echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
