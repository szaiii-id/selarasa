<?php

declare(strict_types=1);

use App\DTOs\Order\CheckoutOrderData;
use App\Exceptions\GracePeriodExhaustedException;
use App\Models\User;
use App\Services\Order\OrderCheckoutService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Child process for OrderCheckoutConcurrencyTest.
 *
 * Boots the application in its own process, pins the clock to the instant the
 * parent decided on, and runs one checkout inside a transaction with short
 * lock/statement timeouts. Prints a single JSON result line.
 */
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

Carbon::setTestNow(Carbon::parse($payload['now']));

$result = DB::transaction(function () use ($payload): array {
    DB::statement("SET LOCAL lock_timeout = '10s'");
    DB::statement("SET LOCAL statement_timeout = '20s'");

    try {
        $user = User::query()->findOrFail((string) $payload['user_id']);

        $result = app(OrderCheckoutService::class)->checkout(
            CheckoutOrderData::fromArray($payload['order']),
            (string) $payload['idempotency_key'],
            $user,
        );

        return [
            'status' => 201,
            'order_id' => (int) $result->order->id,
            'order_number' => (string) $result->order->order_number,
            'replayed' => $result->replayed,
        ];
    } catch (GracePeriodExhaustedException $exception) {
        return ['status' => 409, 'code' => GracePeriodExhaustedException::CODE];
    } catch (Throwable $exception) {
        return [
            'status' => 500,
            'exception' => $exception::class,
            'message' => $exception->getMessage(),
            'sql_state' => $exception instanceof QueryException ? ($exception->errorInfo[0] ?? null) : null,
        ];
    }
});

echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
