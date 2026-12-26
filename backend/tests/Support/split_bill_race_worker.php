<?php

declare(strict_types=1);

use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\ShiftVersionConflictException;
use App\Exceptions\SupervisorApprovalRequiredException;
use App\Models\CashierShift;
use App\Models\OpenBill;
use App\Models\User;
use App\Services\Dining\OpenBillConflictException;
use App\Services\Dining\OpenBillService;
use App\Services\Dining\OpenBillSettleService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Child process for SplitBillConcurrencyTest.
 *
 * Boots the application in its own process and runs one split/settle/open
 * action inside a transaction with short lock/statement timeouts. Prints a
 * single JSON result line so the parent can assert the outcome without
 * sharing a database session.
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

try {
    $result = DB::transaction(function () use ($payload): array {
        DB::statement("SET LOCAL lock_timeout = '10s'");
        DB::statement("SET LOCAL statement_timeout = '20s'");

        $shift = CashierShift::query()->findOrFail((int) $payload['shift_id']);
        $actor = User::query()->findOrFail((string) $payload['actor_id']);

        if ($payload['mode'] === 'split') {
            $bill = OpenBill::query()->findOrFail((int) $payload['bill_id']);
            $splitPayload = [
                'expected_version' => (int) $payload['expected_version'],
                'reason' => $payload['reason'] ?? null,
            ];

            if (isset($payload['items'])) {
                $splitPayload['items'] = $payload['items'];
            } else {
                $splitPayload['item_ids'] = $payload['item_ids'];
            }

            $split = app(OpenBillService::class)->split(
                $shift,
                $bill,
                $splitPayload,
                (string) $payload['idempotency_key'],
                $actor,
            );

            return [
                'status' => 201,
                'source_bill_id' => (int) $split['source_bill']->id,
                'child_bill_id' => (int) $split['child_bill']->id,
                'source_version' => (int) $split['source_bill']->version,
                'split_group_id' => (int) $split['source_bill']->split_group_id,
                'replayed' => $split['replayed'],
            ];
        }

        if ($payload['mode'] === 'settle') {
            $bill = OpenBill::query()->findOrFail((int) $payload['bill_id']);

            $order = app(OpenBillSettleService::class)->settle(
                $shift,
                $bill,
                (int) $payload['expected_version'],
                (string) $payload['expected_grand_total'],
                'none',
                [[
                    'payment_method' => 'cash',
                    'amount' => (string) $payload['expected_grand_total'],
                    'cash_received' => bcadd((string) $payload['expected_grand_total'], '100000.00', 2),
                ]],
                (string) $payload['idempotency_key'],
                $actor,
            );

            return [
                'status' => 201,
                'order_id' => (int) $order->id,
                'order_number' => (string) $order->order_number,
            ];
        }

        if ($payload['mode'] === 'move_group') {
            $bill = OpenBill::query()->findOrFail((int) $payload['bill_id']);
            $moved = app(OpenBillService::class)->moveGroup(
                $shift,
                $bill,
                isset($payload['target_dining_table_id']) ? (int) $payload['target_dining_table_id'] : null,
                (int) $payload['expected_group_version'],
                (int) $payload['expected_bill_version'],
                (string) $payload['idempotency_key'],
                $actor,
                $payload['reason'] ?? null,
            );

            return [
                'status' => 200,
                'bill_id' => (int) $moved->id,
                'dining_table_id' => $moved->dining_table_id,
                'version' => (int) $moved->version,
            ];
        }

        if ($payload['mode'] === 'open') {
            $bill = app(OpenBillService::class)->open(
                $shift,
                [
                    'channel_id' => (int) $payload['channel_id'],
                    'dining_table_id' => (int) $payload['dining_table_id'],
                ],
                $actor,
            );

            return [
                'status' => 201,
                'bill_id' => (int) $bill->id,
                'bill_number' => (string) $bill->bill_number,
                'split_group_id' => (int) $bill->split_group_id,
            ];
        }

        return ['status' => 400, 'message' => 'Unknown mode.'];
    });
} catch (OpenBillConflictException $exception) {
    $result = ['status' => 409, 'code' => $exception->code()];
} catch (ShiftVersionConflictException) {
    $result = ['status' => 409, 'code' => ShiftVersionConflictException::CODE];
} catch (IdempotencyConflictException) {
    $result = ['status' => 409, 'code' => IdempotencyConflictException::CODE];
} catch (SupervisorApprovalRequiredException) {
    $result = ['status' => 403, 'code' => SupervisorApprovalRequiredException::CODE];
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
