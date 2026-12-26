<?php

declare(strict_types=1);

use App\DTOs\StockMovementData;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\StockOpnameConflictException;
use App\Models\Outlet;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\StockOpnameService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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

        if ($payload['mode'] === 'approve') {
            $result = app(StockOpnameService::class)->approve(
                (int) $payload['opname_id'],
                $actor,
                $outletId,
                (int) $payload['expected_version'],
                (string) $payload['idempotency_key'],
            );

            return [
                'status' => 200,
                'replayed' => $result['replayed'],
                'version' => (int) $result['opname']->version,
            ];
        }

        if ($payload['mode'] === 'start') {
            $opname = app(StockOpnameService::class)->start(
                (int) $payload['opname_id'],
                $actor,
                $outletId,
            );

            return [
                'status' => 200,
                'version' => (int) $opname->version,
            ];
        }

        if ($payload['mode'] === 'outbound') {
            $movement = app(InventoryService::class)->processStockMovement(
                new StockMovementData(
                    rawMaterialId: (int) $payload['raw_material_id'],
                    movementType: (string) ($payload['movement_type'] ?? 'SALE_OUT'),
                    quantity: (float) $payload['quantity'],
                    reason: (string) ($payload['reason'] ?? 'Concurrent opname race movement'),
                    referenceId: (string) ($payload['reference_id'] ?? 'race-opname-outbound'),
                ),
                $actor,
                (string) $payload['idempotency_key'],
                Outlet::query()->findOrFail($outletId),
            );

            return [
                'status' => 201,
                'movement_id' => (int) $movement->movement?->id,
            ];
        }

        return ['status' => 400, 'message' => 'Unknown mode.'];
    });
} catch (StockOpnameConflictException $exception) {
    $result = ['status' => 409, 'code' => $exception->errorCode];
} catch (IdempotencyConflictException) {
    $result = ['status' => 409, 'code' => IdempotencyConflictException::CODE];
} catch (InsufficientStockException) {
    $result = ['status' => 422, 'code' => 'insufficient_stock'];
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
