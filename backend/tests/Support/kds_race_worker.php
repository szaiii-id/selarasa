<?php

declare(strict_types=1);

use App\Exceptions\KdsConflictException;
use App\Models\KdsTicket;
use App\Models\KdsTicketItem;
use App\Models\OpenBillItem;
use App\Models\User;
use App\Services\Kds\KdsTicketService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Child process for KdsConcurrencyTest.
 *
 * Boots the application in its own process and runs one KDS ticket mutation
 * inside a transaction with short lock/statement timeouts. Prints a single
 * JSON result line so the parent can assert the outcome without sharing a
 * database session.
 *
 * @var list<string> $argv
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

        $actor = User::query()->findOrFail((string) $payload['actor_id']);
        $ticket = KdsTicket::query()->findOrFail((int) $payload['ticket_id']);
        $service = app(KdsTicketService::class);

        if ($payload['mode'] === 'bump') {
            $updated = $service->ticketAction(
                $ticket,
                'bump',
                (int) $payload['expected_version'],
                $actor,
            );

            return [
                'status' => 200,
                'ticket_status' => $updated->status,
                'version' => (int) $updated->version,
            ];
        }

        if ($payload['mode'] === 'item_status') {
            $updated = $service->updateItemStatus(
                $ticket,
                (int) $payload['item_id'],
                (string) $payload['item_status'],
                (int) $payload['expected_version'],
                $actor,
            );

            return [
                'status' => 200,
                'ticket_status' => $updated->status,
                'version' => (int) $updated->version,
            ];
        }

        if ($payload['mode'] === 'void') {
            $openBillItem = OpenBillItem::query()->findOrFail((int) $payload['open_bill_item_id']);
            $service->notifyOpenBillItemVoided(
                $openBillItem,
                (string) ($payload['reason'] ?? 'Race void'),
                $actor,
            );

            $kdsItem = KdsTicketItem::query()->findOrFail((int) $payload['item_id']);

            return [
                'status' => 200,
                'voided_qty' => (int) $kdsItem->voided_qty,
                'acked_void_qty' => (int) $kdsItem->acked_void_qty,
                'ticket_status' => (string) KdsTicket::query()->findOrFail($ticket->id)->status,
            ];
        }

        return ['status' => 400, 'message' => 'Unknown mode.'];
    });
} catch (KdsConflictException $exception) {
    $result = ['status' => 409, 'code' => $exception->code()];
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
