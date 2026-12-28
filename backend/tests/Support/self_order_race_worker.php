<?php

declare(strict_types=1);

use App\Exceptions\SelfOrderException;
use App\Models\CashierShift;
use App\Models\User;
use App\Services\SelfOrder\SelfOrderConfirmationService;
use App\Services\SelfOrder\SelfOrderService;
use App\Services\SelfOrder\TableQrService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Validation\ValidationException;

/**
 * Child process for SelfOrderConcurrencyTest.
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
    if ($payload['mode'] === 'submit') {
        $qr = app(TableQrService::class)->findActiveByToken((string) $payload['qr_token']);
        $result = app(SelfOrderService::class)->submit(
            $qr,
            $payload['order_payload'],
            (string) $payload['idempotency_key'],
        );

        $result = [
            'status' => $result['replayed'] ? 200 : 201,
            'request_id' => (int) $result['request']->id,
            'request_code' => (string) $result['request']->request_code,
            'tracking_token' => $result['tracking_token'],
            'replayed' => $result['replayed'],
        ];
    } elseif ($payload['mode'] === 'confirm') {
        $shift = CashierShift::query()->findOrFail((int) $payload['shift_id']);
        $actor = User::query()->findOrFail((string) $payload['actor_id']);
        $result = app(SelfOrderConfirmationService::class)->confirm(
            $shift,
            (int) $payload['request_id'],
            $actor,
            isset($payload['idempotency_key']) ? (string) $payload['idempotency_key'] : null,
        );

        $result = [
            'status' => 200,
            'request_status' => $result['request']->status,
            'open_bill_id' => $result['open_bill_id'],
            'round_no' => $result['open_bill_round_no'],
        ];
    } elseif ($payload['mode'] === 'reject') {
        $shift = CashierShift::query()->findOrFail((int) $payload['shift_id']);
        $actor = User::query()->findOrFail((string) $payload['actor_id']);
        $result = app(SelfOrderConfirmationService::class)->reject(
            $shift,
            (int) $payload['request_id'],
            (string) $payload['reason'],
            $actor,
        );

        $result = [
            'status' => 200,
            'request_status' => $result['request']->status,
        ];
    } else {
        $result = ['status' => 400, 'message' => 'Unknown mode.'];
    }
} catch (SelfOrderException $exception) {
    $result = ['status' => $exception->httpStatus(), 'code' => $exception->code()];
} catch (ValidationException $exception) {
    $result = ['status' => 422, 'errors' => $exception->errors()];
} catch (Throwable $exception) {
    $result = [
        'status' => 500,
        'exception' => $exception::class,
        'message' => $exception->getMessage(),
    ];
}

echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
