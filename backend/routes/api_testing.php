<?php

use App\Http\Controllers\Api\V1\Auth\LogoutController;
use App\Http\Controllers\Api\V1\Auth\MeController;
use App\Http\Controllers\Api\V1\BackOffice\Auth\LoginController as BackOfficeLoginController;
use App\Http\Controllers\Api\V1\BackOffice\Catalog\CatalogSettingController;
use App\Http\Controllers\Api\V1\BackOffice\Catalog\ChannelBulkPricingController;
use App\Http\Controllers\Api\V1\BackOffice\Catalog\ChannelModifierPriceController;
use App\Http\Controllers\Api\V1\BackOffice\Catalog\ChannelVariantPriceController;
use App\Http\Controllers\Api\V1\BackOffice\Catalog\ModifierGroupController;
use App\Http\Controllers\Api\V1\BackOffice\Catalog\ModifierOptionController;
use App\Http\Controllers\Api\V1\BackOffice\Catalog\ModifierRuleController;
use App\Http\Controllers\Api\V1\BackOffice\Catalog\ModifierSimulationController;
use App\Http\Controllers\Api\V1\BackOffice\Catalog\OutletProductVariantController;
use App\Http\Controllers\Api\V1\BackOffice\Catalog\OutletSalesChannelController;
use App\Http\Controllers\Api\V1\BackOffice\Catalog\ProductCategoryController;
use App\Http\Controllers\Api\V1\BackOffice\Catalog\ProductController;
use App\Http\Controllers\Api\V1\BackOffice\Catalog\ProductModifierGroupController;
use App\Http\Controllers\Api\V1\BackOffice\Catalog\ProductVariantController;
use App\Http\Controllers\Api\V1\BackOffice\Catalog\RecipeOverviewController;
use App\Http\Controllers\Api\V1\BackOffice\Catalog\RecipeRevisionController;
use App\Http\Controllers\Api\V1\BackOffice\Catalog\SalesChannelController;
use App\Http\Controllers\Api\V1\BackOffice\Catalog\VariantRecipeController;
use App\Http\Controllers\Api\V1\BackOffice\Dining\DiningAreaController as BackOfficeDiningAreaController;
use App\Http\Controllers\Api\V1\BackOffice\Dining\DiningSettingController as BackOfficeDiningSettingController;
use App\Http\Controllers\Api\V1\BackOffice\Dining\DiningTableController as BackOfficeDiningTableController;
use App\Http\Controllers\Api\V1\BackOffice\Dining\OpenBillMonitoringController as BackOfficeOpenBillController;
use App\Http\Controllers\Api\V1\BackOffice\Inventory\InventorySettingController;
use App\Http\Controllers\Api\V1\BackOffice\Inventory\RawMaterialCategoryController;
use App\Http\Controllers\Api\V1\BackOffice\Inventory\RawMaterialController;
use App\Http\Controllers\Api\V1\BackOffice\Inventory\RefundRestockController;
use App\Http\Controllers\Api\V1\BackOffice\Inventory\StockMovementController;
use App\Http\Controllers\Api\V1\BackOffice\Inventory\StockMovementRequestController;
use App\Http\Controllers\Api\V1\BackOffice\Inventory\StockOpnameController;
use App\Http\Controllers\Api\V1\BackOffice\Inventory\StockTransferController;
use App\Http\Controllers\Api\V1\BackOffice\Inventory\UnitController;
use App\Http\Controllers\Api\V1\BackOffice\Inventory\UnitConversionController;
use App\Http\Controllers\Api\V1\BackOffice\Kds\StationController as BackOfficeKdsStationController;
use App\Http\Controllers\Api\V1\BackOffice\Kds\StationRouteController as BackOfficeKdsRouteController;
use App\Http\Controllers\Api\V1\BackOffice\OfflineSync\OfflineSyncController as BackOfficeOfflineSyncController;
use App\Http\Controllers\Api\V1\BackOffice\Ops\OpsHealthController as BackOfficeOpsHealthController;
use App\Http\Controllers\Api\V1\BackOffice\Order\OrderController as BackOfficeOrderController;
use App\Http\Controllers\Api\V1\BackOffice\Outlet\OutletController;
use App\Http\Controllers\Api\V1\BackOffice\Payment\MdrRateController;
use App\Http\Controllers\Api\V1\BackOffice\Payment\OrderRefundController;
use App\Http\Controllers\Api\V1\BackOffice\Payment\PaymentIntentBackOfficeController;
use App\Http\Controllers\Api\V1\BackOffice\Payment\PaymentLinkController as BackOfficePaymentLinkController;
use App\Http\Controllers\Api\V1\BackOffice\Payment\PaymentRefundController;
use App\Http\Controllers\Api\V1\BackOffice\Payment\PaymentSettingController;
use App\Http\Controllers\Api\V1\BackOffice\Payment\RemoteOrderRecoveryController;
use App\Http\Controllers\Api\V1\BackOffice\Payment\SettlementController;
use App\Http\Controllers\Api\V1\BackOffice\Printing\PrinterController as BackOfficePrinterController;
use App\Http\Controllers\Api\V1\BackOffice\Printing\PrintJobController as BackOfficePrintJobController;
use App\Http\Controllers\Api\V1\BackOffice\Printing\StationRouteController as BackOfficeStationRouteController;
use App\Http\Controllers\Api\V1\BackOffice\Purchasing\ApAgingController;
use App\Http\Controllers\Api\V1\BackOffice\Purchasing\GoodsReceiptController;
use App\Http\Controllers\Api\V1\BackOffice\Purchasing\PurchaseOrderController;
use App\Http\Controllers\Api\V1\BackOffice\Purchasing\SupplierController;
use App\Http\Controllers\Api\V1\BackOffice\Purchasing\SupplierInvoiceController;
use App\Http\Controllers\Api\V1\BackOffice\Purchasing\SupplierPaymentController;
use App\Http\Controllers\Api\V1\BackOffice\Report\ConsolidatedReportController;
use App\Http\Controllers\Api\V1\BackOffice\Report\InventoryReportController;
use App\Http\Controllers\Api\V1\BackOffice\Report\ReportController;
use App\Http\Controllers\Api\V1\BackOffice\SelfOrder\SelfOrderController as BackOfficeSelfOrderController;
use App\Http\Controllers\Api\V1\BackOffice\Shift\CashierShiftController as BackOfficeCashierShiftController;
use App\Http\Controllers\Api\V1\BackOffice\Shift\ShiftController;
use App\Http\Controllers\Api\V1\BackOffice\User\UserController;
use App\Http\Controllers\Api\V1\Pos\Auth\LoginController as PosLoginController;
use App\Http\Controllers\Api\V1\Pos\Auth\VerifyPinController;
use App\Http\Controllers\Api\V1\Pos\Catalog\PosCatalogController;
use App\Http\Controllers\Api\V1\Pos\Dining\DiningController;
use App\Http\Controllers\Api\V1\Pos\Kds\KdsController as PosKdsController;
use App\Http\Controllers\Api\V1\Pos\Offline\OfflineController as PosOfflineController;
use App\Http\Controllers\Api\V1\Pos\Order\OrderController as PosOrderController;
use App\Http\Controllers\Api\V1\Pos\Order\OrderPaymentController as PosOrderPaymentController;
use App\Http\Controllers\Api\V1\Pos\Payment\PaymentIntentController;
use App\Http\Controllers\Api\V1\Pos\Payment\PaymentLinkController as PosPaymentLinkController;
use App\Http\Controllers\Api\V1\Pos\Printing\PrintingController as PosPrintingController;
use App\Http\Controllers\Api\V1\Pos\SelfOrder\SelfOrderController as PosSelfOrderController;
use App\Http\Controllers\Api\V1\Pos\Shift\CashierShiftController;
use App\Http\Controllers\Api\V1\Pos\Shift\ShiftController as PosShiftController;
use App\Http\Controllers\Api\V1\PublicPay\PublicPaymentLinkController;
use App\Http\Controllers\Api\V1\PublicSelfOrder\PublicSelfOrderController;
use App\Http\Controllers\Api\V1\Webhook\WebhookController;
use App\Http\Middleware\PublicPaySecurityHeaders;
use App\Http\Middleware\RejectCardDataFields;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| K6 / Load Testing Routes (No Throttle)
|--------------------------------------------------------------------------
| Rute ini didaftarkan khusus di lingkungan non-production melalui
| bootstrap/app.php dengan prefix '/api-test/v1'.
*/

Route::prefix('v1')->group(function () {

    /*
    |--------------------------------------------------------------------------
    | 0. PUBLIC PAYMENT GATEWAY WEBHOOKS (Load Testing, No Throttle)
    |--------------------------------------------------------------------------
    */
    Route::prefix('webhooks/payments')->name('test.v1.webhooks.payments.')->group(function () {

        Route::post('/{provider}', [WebhookController::class, 'receive'])->name('receive');
        Route::post('/{provider}/{profile}', [WebhookController::class, 'receiveWithProfile'])->name('receive.profile');

    });

    /*
    |--------------------------------------------------------------------------
    | 0b. PUBLIC PAYMENT LINK PAGE (PRD-SR-PAY-003 v1.1)
    |--------------------------------------------------------------------------
    | Token possession authorizes only the matching payment link. No Sanctum
    | session/CSRF; dedicated rate limits guard reads and channel initiation.
    */
    Route::prefix('public/pay')
        ->name('test.v1.public.pay.')
        ->middleware([PublicPaySecurityHeaders::class, RejectCardDataFields::class])
        ->group(function () {
            Route::get('/{token}', [PublicPaymentLinkController::class, 'show'])
                ->name('show');
            Route::post('/{token}/intents', [PublicPaymentLinkController::class, 'initiate'])
                ->name('intents.store');
            Route::post('/{token}/select-channel', [PublicPaymentLinkController::class, 'initiate'])
                ->name('select-channel');
            Route::get('/{token}/intents/{uuid}', [PublicPaymentLinkController::class, 'intent'])
                ->whereUuid('uuid')->name('intents.show');
            Route::post('/{token}/intents/{uuid}/refresh', [PublicPaymentLinkController::class, 'refresh'])
                ->whereUuid('uuid')->name('intents.refresh');
            Route::post('/{token}/intents/{uuid}/cancel', [PublicPaymentLinkController::class, 'cancel'])
                ->whereUuid('uuid')->name('intents.cancel');
            Route::delete('/{token}/intents/{uuid}', [PublicPaymentLinkController::class, 'cancel'])
                ->whereUuid('uuid')->name('intents.destroy');
            Route::post('/{token}/payment-intents', [PublicPaymentLinkController::class, 'initiate'])
                ->name('payment-intents.store');
            Route::get('/{token}/intents/{uuid}/status', [PublicPaymentLinkController::class, 'intent'])
                ->whereUuid('uuid')->name('intents.status');
            Route::post('/{token}/channel', [PublicPaymentLinkController::class, 'initiate'])
                ->name('channel.select');
        });

    /*
    |--------------------------------------------------------------------------
    | 0c. PUBLIC TABLE QR SELF-ORDER (Load Testing, No Throttle)
    |--------------------------------------------------------------------------
    */
    Route::prefix('public/self-order')
        ->name('test.v1.public.self-order.')
        ->middleware([PublicPaySecurityHeaders::class, RejectCardDataFields::class])
        ->group(function () {
            Route::get('/{token}', [PublicSelfOrderController::class, 'show'])
                ->name('show');
            Route::get('/{token}/menu', [PublicSelfOrderController::class, 'menu'])
                ->name('menu');
            Route::post('/{token}/quote', [PublicSelfOrderController::class, 'quote'])
                ->name('quote');
            Route::post('/{token}/requests', [PublicSelfOrderController::class, 'submit'])
                ->name('requests.store');
            Route::get('/{token}/requests/{trackingToken}', [PublicSelfOrderController::class, 'status'])
                ->where('trackingToken', '[A-Za-z0-9_-]{32,128}')
                ->name('requests.show');
            Route::post('/{token}/requests/{trackingToken}/cancel', [PublicSelfOrderController::class, 'cancel'])
                ->where('trackingToken', '[A-Za-z0-9_-]{32,128}')
                ->name('requests.cancel');
            Route::delete('/{token}/requests/{trackingToken}', [PublicSelfOrderController::class, 'cancel'])
                ->where('trackingToken', '[A-Za-z0-9_-]{32,128}')
                ->name('requests.destroy.alias');
            Route::post('/{token}/orders', [PublicSelfOrderController::class, 'submit'])
                ->name('orders.store.alias');
            Route::get('/{token}/orders/{trackingToken}', [PublicSelfOrderController::class, 'status'])
                ->where('trackingToken', '[A-Za-z0-9_-]{32,128}')
                ->name('orders.show.alias');
            Route::post('/{token}/orders/{trackingToken}/cancel', [PublicSelfOrderController::class, 'cancel'])
                ->where('trackingToken', '[A-Za-z0-9_-]{32,128}')
                ->name('orders.cancel.alias');
        });

    /*
    |--------------------------------------------------------------------------
    | 1. PUBLIC AUTHENTICATION ROUTES (Load Testing)
    |--------------------------------------------------------------------------
    | Separate login endpoints for Back-Office and POS testing.
    | (URL disamakan persis dengan PROD, tanpa middleware throttle)
    */
    Route::post('/backoffice/auth/login', BackOfficeLoginController::class)
        ->name('test.v1.backoffice.auth.login');

    Route::post('/pos/auth/login', PosLoginController::class)
        ->name('test.v1.pos.auth.login');

    /*
    |--------------------------------------------------------------------------
    | 2. PROTECTED SHARED AUTH ROUTES
    |--------------------------------------------------------------------------
    | (Tanpa throttle:api, hanya auth:sanctum dan active)
    */
    Route::middleware(['auth:sanctum', 'active'])->group(function () {

        Route::prefix('auth')->group(function () {
            Route::get('/me', MeController::class)->name('test.v1.auth.me');
            Route::post('/logout', LogoutController::class)->name('test.v1.auth.logout');
        });

    });

    /*
    |--------------------------------------------------------------------------
    | 3. PROTECTED BACK-OFFICE ROUTES (Load Testing)
    |--------------------------------------------------------------------------
    | Main Back-Office Gateway tanpa throttle.
    | Role guard tetap dipertahankan untuk memastikan otorisasi berjalan normal.
    */
    Route::middleware(['auth:sanctum', 'active', 'role:admin,manager,inventory', 'outlet.context'])
        ->prefix('backoffice')
        ->group(function () {

            /*
            |----------------------------------------------------------------------
            | HR & OPERATIONS RESTRICTED AREA (Admin & Manager only)
            |----------------------------------------------------------------------
            */
            Route::middleware(['role:admin,manager'])->group(function () {

                // ==========================================
                // USER MANAGEMENT MODULE (HR)
                // ==========================================
                Route::prefix('users')->name('test.v1.backoffice.users.')->group(function () {
                    Route::patch('/{user}/deactivate', [UserController::class, 'deactivate'])
                        ->name('deactivate');
                    Route::patch('/{user}/activate', [UserController::class, 'activate'])
                        ->name('activate');
                });

                Route::apiResource('users', UserController::class)
                    ->names('test.v1.backoffice.users');

                Route::prefix('users/{user}/outlets')->name('test.v1.backoffice.users.outlets.')->group(function () {
                    Route::get('/', [UserController::class, 'showOutlets'])->name('show');
                    Route::put('/', [UserController::class, 'updateOutlets'])->name('update');
                });

                Route::prefix('outlets')->name('test.v1.backoffice.outlets.')->group(function () {
                    Route::get('/', [OutletController::class, 'index'])->name('index');
                    Route::get('/{outlet}', [OutletController::class, 'show'])->whereNumber('outlet')->name('show');
                    Route::post('/', [OutletController::class, 'store'])->middleware('role:admin')->name('store');
                    Route::put('/{outlet}', [OutletController::class, 'update'])->whereNumber('outlet')->middleware('role:admin')->name('update');
                });

                // ==========================================
                // SHIFT MANAGEMENT (MASTER DATA)
                // ==========================================
                Route::prefix('shifts')->name('test.v1.backoffice.shifts.')->group(function () {
                    // Custom route for dropdowns (must be placed before apiResource)
                    Route::get('/active', [ShiftController::class, 'active'])
                        ->name('active');
                });

                Route::apiResource('shifts', ShiftController::class)
                    ->except(['show'])
                    ->names('test.v1.backoffice.shifts');

                // ==========================================
                // CASHIER SHIFT MONITORING & FORCE CLOSE
                // ==========================================
                Route::prefix('cashier-shifts')->name('test.v1.backoffice.cashier-shifts.')->group(function () {
                    Route::get('/reconciliation-settings', [BackOfficeCashierShiftController::class, 'showSettings'])
                        ->name('reconciliation-settings.show');
                    Route::put('/reconciliation-settings', [BackOfficeCashierShiftController::class, 'updateSettings'])
                        ->name('reconciliation-settings.update');

                    Route::get('/', [BackOfficeCashierShiftController::class, 'index'])
                        ->name('index');
                    Route::get('/{id}/cash-movements', [BackOfficeCashierShiftController::class, 'cashMovements'])->whereNumber('id')->name('cash-movements.index');
                    Route::post('/{id}/cash-movements', [BackOfficeCashierShiftController::class, 'storeCashMovement'])->whereNumber('id')->name('cash-movements.store');
                    Route::get('/{id}/x-report', [BackOfficeCashierShiftController::class, 'xReport'])->whereNumber('id')->name('x-report');
                    Route::get('/{id}/z-report', [BackOfficeCashierShiftController::class, 'zReport'])->whereNumber('id')->name('z-report');
                    Route::post('/{id}/force-close', [BackOfficeCashierShiftController::class, 'forceClose'])
                        ->whereNumber('id')
                        ->name('force-close');
                    Route::post('/{id}/reconcile', [BackOfficeCashierShiftController::class, 'reconcile'])->whereNumber('id')->name('reconcile');
                    Route::post('/{id}/closing-note', [BackOfficeCashierShiftController::class, 'closingNote'])->whereNumber('id')->name('closing-note');
                });

                // ==========================================
                // REPORTS & ANALYTICS
                // ==========================================
                Route::prefix('reports')->name('test.v1.backoffice.reports.')->group(function () {
                    Route::middleware(['role:admin,manager'])->group(function () {
                        Route::get('/dashboard', [ReportController::class, 'dashboard'])->name('dashboard');
                        Route::get('/sales', [ReportController::class, 'sales'])->name('sales');
                        Route::get('/products', [ReportController::class, 'products'])->name('products');
                        Route::get('/shifts', [ReportController::class, 'shifts'])->name('shifts');
                        Route::get('/{type}/export', [ReportController::class, 'export'])
                            ->whereIn('type', ['sales', 'products', 'shifts'])
                            ->name('export');
                    });
                });

                // ==========================================
                // DINING & OPEN BILL MONITORING
                // ==========================================
                Route::prefix('dining-areas')->name('test.v1.backoffice.dining-areas.')->group(function () {
                    Route::get('/', [BackOfficeDiningAreaController::class, 'index'])->name('index');
                    Route::post('/', [BackOfficeDiningAreaController::class, 'store'])->name('store');
                    Route::put('/{area}', [BackOfficeDiningAreaController::class, 'update'])->whereNumber('area')->name('update');
                });
                Route::prefix('dining-tables')->name('test.v1.backoffice.dining-tables.')->group(function () {
                    Route::get('/', [BackOfficeDiningTableController::class, 'index'])->name('index');
                    Route::post('/', [BackOfficeDiningTableController::class, 'store'])->name('store');
                    Route::put('/{table}', [BackOfficeDiningTableController::class, 'update'])->whereNumber('table')->name('update');
                });
                Route::prefix('dining')->name('test.v1.backoffice.dining.')->group(function () {
                    Route::get('/settings', [BackOfficeDiningSettingController::class, 'show'])->name('settings.show');
                    Route::put('/settings', [BackOfficeDiningSettingController::class, 'update'])->middleware('role:admin')->name('settings.update');
                });
                // ==========================================
                // SELF ORDER QR, SETTINGS & HISTORY (PRD-SR-SO-001)
                // ==========================================
                Route::prefix('self-order')->name('test.v1.backoffice.self-order.')->group(function () {
                    Route::get('tables', [BackOfficeSelfOrderController::class, 'tables'])->name('tables.index');
                    Route::post('tables/{table}/qr', [BackOfficeSelfOrderController::class, 'generateQr'])
                        ->whereNumber('table')
                        ->middleware('role:admin')
                        ->name('tables.qr.store');
                    Route::post('tables/{table}/qr/revoke', [BackOfficeSelfOrderController::class, 'revokeQr'])
                        ->whereNumber('table')
                        ->middleware('role:admin')
                        ->name('tables.qr.revoke');
                    Route::get('settings', [BackOfficeSelfOrderController::class, 'showSettings'])->name('settings.show');
                    Route::put('settings', [BackOfficeSelfOrderController::class, 'updateSettings'])
                        ->middleware('role:admin')
                        ->name('settings.update');
                    Route::get('requests', [BackOfficeSelfOrderController::class, 'requests'])->name('requests.index');
                });

                Route::get('open-bill-events', [BackOfficeOpenBillController::class, 'events'])->name('test.v1.backoffice.open-bill-events.index');
                Route::prefix('open-bills')->name('test.v1.backoffice.open-bills.')->group(function () {
                    Route::get('/', [BackOfficeOpenBillController::class, 'index'])->name('index');
                    Route::get('/{id}', [BackOfficeOpenBillController::class, 'show'])->whereNumber('id')->name('show');
                    Route::post('/{id}/force-cancel', [BackOfficeOpenBillController::class, 'forceCancel'])->whereNumber('id')->name('force-cancel');
                });

                // ==========================================
                // PAYMENT SETTINGS
                // ==========================================
                Route::prefix('payments')->name('test.v1.backoffice.payments.')->group(function () {
                    Route::get('/settings', [PaymentSettingController::class, 'show'])->name('settings.show');
                    Route::put('/settings', [PaymentSettingController::class, 'update'])
                        ->middleware('role:admin')
                        ->name('settings.update');

                    Route::get('/mdr-rates', [MdrRateController::class, 'index'])->name('mdr-rates.index');
                    Route::post('/mdr-rates', [MdrRateController::class, 'store'])
                        ->middleware('role:admin')
                        ->name('mdr-rates.store');
                    Route::put('/mdr-rates/{id}', [MdrRateController::class, 'update'])
                        ->whereNumber('id')
                        ->middleware('role:admin')
                        ->name('mdr-rates.update');
                    Route::post('/mdr-rates/{id}/close', [MdrRateController::class, 'close'])
                        ->whereNumber('id')
                        ->middleware('role:admin')
                        ->name('mdr-rates.close');

                    Route::get('/settlements', [SettlementController::class, 'index'])->name('settlements.index');
                    Route::post('/settlements', [SettlementController::class, 'store'])
                        ->middleware('role:admin')
                        ->name('settlements.store');

                    Route::get('/intents', [PaymentIntentBackOfficeController::class, 'index'])->name('intents.index');
                    Route::get('/intents/{uuid}', [PaymentIntentBackOfficeController::class, 'show'])
                        ->whereUuid('uuid')
                        ->name('intents.show');
                    Route::post('/intents/{uuid}/retry-settle', [PaymentIntentBackOfficeController::class, 'retrySettle'])
                        ->whereUuid('uuid')
                        ->name('intents.retry-settle');
                    Route::post('/intents/{uuid}/resolve-unsettled', [PaymentIntentBackOfficeController::class, 'resolveUnsettled'])
                        ->whereUuid('uuid')
                        ->middleware('role:admin')
                        ->name('intents.resolve-unsettled');
                    Route::post('/intents/{uuid}/refunds', [PaymentIntentBackOfficeController::class, 'storeRefund'])
                        ->whereUuid('uuid')
                        ->name('intents.refunds.store');
                    Route::post('/orders/{order}/refunds', [OrderRefundController::class, 'store'])
                        ->whereNumber('order')
                        ->name('orders.refunds.store');
                    Route::post('/refunds/{uuid}/resolve-manual', [PaymentRefundController::class, 'resolveManual'])
                        ->whereUuid('uuid')
                        ->middleware('role:admin')
                        ->name('refunds.resolve-manual');
                });

                // ==========================================
                // REMOTE PAYMENT LINKS & CHANNELS (PRD-SR-PAY-003 v1.1)
                // ==========================================
                Route::get('payments/remote-channels', [BackOfficePaymentLinkController::class, 'channels'])
                    ->name('test.v1.backoffice.payments.remote-channels.index');

                Route::prefix('payment-links')->name('test.v1.backoffice.payment-links.')->group(function () {
                    Route::get('/channels', [BackOfficePaymentLinkController::class, 'channels'])->name('channels');
                    Route::get('/', [BackOfficePaymentLinkController::class, 'index'])->name('index');
                    Route::post('/', [BackOfficePaymentLinkController::class, 'store'])->name('store');
                    Route::get('/{id}', [BackOfficePaymentLinkController::class, 'show'])->whereNumber('id')->name('show');
                    Route::get('/{id}/events', [BackOfficePaymentLinkController::class, 'events'])->whereNumber('id')->name('events');
                    Route::post('/{id}/cancel', [BackOfficePaymentLinkController::class, 'cancel'])->whereNumber('id')->name('cancel');
                    Route::post('/{id}/reissue', [BackOfficePaymentLinkController::class, 'reissue'])->whereNumber('id')->name('reissue');
                    Route::delete('/{id}', [BackOfficePaymentLinkController::class, 'cancel'])->whereNumber('id')->name('destroy');
                });
                Route::prefix('finance/payment-links')->name('test.v1.backoffice.finance.payment-links.')->group(function () {
                    Route::get('/', [BackOfficePaymentLinkController::class, 'index'])->name('index');
                    Route::post('/', [BackOfficePaymentLinkController::class, 'store'])->name('store');
                    Route::get('/channels', [BackOfficePaymentLinkController::class, 'channels'])->name('channels');
                    Route::get('/{id}', [BackOfficePaymentLinkController::class, 'show'])->whereNumber('id')->name('show');
                    Route::get('/{id}/events', [BackOfficePaymentLinkController::class, 'events'])->whereNumber('id')->name('events');
                    Route::post('/{id}/cancel', [BackOfficePaymentLinkController::class, 'cancel'])->whereNumber('id')->name('cancel');
                    Route::post('/{id}/reissue', [BackOfficePaymentLinkController::class, 'reissue'])->whereNumber('id')->name('reissue');
                    Route::delete('/{id}', [BackOfficePaymentLinkController::class, 'cancel'])->whereNumber('id')->name('destroy');
                });

                Route::post('orders/{order}/retry-stock-deduction', [RemoteOrderRecoveryController::class, 'retryStock'])
                    ->whereNumber('order')->name('test.v1.backoffice.orders.retry-stock-deduction');
                Route::post('orders/{order}/retry-stock', [RemoteOrderRecoveryController::class, 'retryStock'])
                    ->whereNumber('order')->name('test.v1.backoffice.orders.retry-stock');
                Route::post('orders/{order}/release-kds', [RemoteOrderRecoveryController::class, 'releaseKds'])
                    ->whereNumber('order')->name('test.v1.backoffice.orders.release-kds');

                // ==========================================
                // THERMAL PRINTING (PRD-SR-PRT-001)
                // ==========================================
                Route::prefix('printers')->name('test.v1.backoffice.printers.')->group(function () {
                    Route::get('/', [BackOfficePrinterController::class, 'index'])->name('index');
                    Route::post('/', [BackOfficePrinterController::class, 'store'])->middleware('role:admin')->name('store');
                    Route::get('/{id}', [BackOfficePrinterController::class, 'show'])->whereNumber('id')->name('show');
                    Route::put('/{id}', [BackOfficePrinterController::class, 'update'])->whereNumber('id')->middleware('role:admin')->name('update');
                    Route::delete('/{id}', [BackOfficePrinterController::class, 'destroy'])->whereNumber('id')->middleware('role:admin')->name('destroy');
                    Route::post('/{id}/test-print', [BackOfficePrinterController::class, 'testPrint'])->whereNumber('id')->middleware('role:admin')->name('test-print');
                });

                Route::prefix('print-station-routes')->name('test.v1.backoffice.print-station-routes.')->group(function () {
                    Route::get('/', [BackOfficeStationRouteController::class, 'index'])->name('index');
                    Route::post('/', [BackOfficeStationRouteController::class, 'store'])->middleware('role:admin')->name('store');
                    Route::put('/{id}', [BackOfficeStationRouteController::class, 'update'])->whereNumber('id')->middleware('role:admin')->name('update');
                    Route::delete('/{id}', [BackOfficeStationRouteController::class, 'destroy'])->whereNumber('id')->middleware('role:admin')->name('destroy');
                });

                Route::prefix('print-jobs')->name('test.v1.backoffice.print-jobs.')->group(function () {
                    Route::get('/', [BackOfficePrintJobController::class, 'index'])->name('index');
                    Route::get('/{id}', [BackOfficePrintJobController::class, 'show'])->whereNumber('id')->name('show');
                    Route::post('/{id}/reprint', [BackOfficePrintJobController::class, 'reprint'])->whereNumber('id')->middleware('role:admin')->name('reprint');
                    Route::post('/{id}/open-drawer', [BackOfficePrintJobController::class, 'openDrawer'])->whereNumber('id')->middleware('role:admin')->name('open-drawer');
                });

                // ==========================================
                // KDS STATION & ROUTING SETTINGS (PRD-SR-KDS-001)
                // ==========================================
                Route::prefix('kds')->name('test.v1.backoffice.kds.')->group(function () {
                    Route::prefix('stations')->name('stations.')->group(function () {
                        Route::get('/', [BackOfficeKdsStationController::class, 'index'])->name('index');
                        Route::post('/', [BackOfficeKdsStationController::class, 'store'])->name('store');
                        Route::put('/{id}', [BackOfficeKdsStationController::class, 'update'])->whereNumber('id')->name('update');
                        Route::delete('/{id}', [BackOfficeKdsStationController::class, 'destroy'])->whereNumber('id')->name('destroy');
                    });

                    Route::prefix('routes')->name('routes.')->group(function () {
                        Route::get('/', [BackOfficeKdsRouteController::class, 'index'])->name('index');
                        Route::put('/', [BackOfficeKdsRouteController::class, 'update'])->name('update');
                    });
                });

                // ==========================================
                // ORDER MONITORING & VOID
                // ==========================================
                Route::prefix('orders')->name('test.v1.backoffice.orders.')->group(function () {
                    Route::get('/', [BackOfficeOrderController::class, 'index'])->name('index');
                    Route::get('/{order}', [BackOfficeOrderController::class, 'show'])->whereNumber('order')->name('show');
                    Route::post('/{order}/void', [BackOfficeOrderController::class, 'void'])->whereNumber('order')->name('void');
                    Route::post('/{order}/refunds', [OrderRefundController::class, 'store'])->whereNumber('order')->name('refunds.store');
                });

                /*
                |----------------------------------------------------------------------
                | INVENTORY MANAGEMENT AREA (Load Testing)
                |----------------------------------------------------------------------
                */
                Route::prefix('inventory')->name('test.v1.backoffice.inventory.')->group(function () {
                    Route::apiResource('categories', RawMaterialCategoryController::class)->names('categories');
                    Route::apiResource('materials', RawMaterialController::class)->except(['destroy'])->names('materials');
                    Route::get('materials/{id}/units', [RawMaterialController::class, 'units'])->name('materials.units');
                    Route::get('materials/{id}/cost-history', [RawMaterialController::class, 'costHistory'])->name('materials.cost-history');
                    Route::get('valuation-summary', [RawMaterialController::class, 'valuationSummary'])->name('valuation-summary');
                    Route::post('movements/preview', [StockMovementController::class, 'preview'])->name('movements.preview');
                    Route::post('movements/{id}/reverse', [StockMovementController::class, 'reverse'])->name('movements.reverse');
                    Route::apiResource('movements', StockMovementController::class)->only(['index', 'store'])->names('movements');
                    Route::prefix('refund-restocks')->name('refund-restocks.')->group(function () {
                        Route::get('/', [RefundRestockController::class, 'index'])->name('index');
                        Route::get('/{id}', [RefundRestockController::class, 'show'])->whereNumber('id')->name('show');
                        Route::post('/{id}/retry', [RefundRestockController::class, 'retry'])->whereNumber('id')->middleware('role:admin,manager')->name('retry');
                        Route::post('/{id}/dismiss', [RefundRestockController::class, 'dismiss'])->whereNumber('id')->middleware('role:admin,manager')->name('dismiss');
                    });
                    Route::prefix('movement-requests')->name('movement-requests.')->group(function () {
                        Route::get('/', [StockMovementRequestController::class, 'index'])->name('index');
                        Route::post('/{id}/approve', [StockMovementRequestController::class, 'approve'])->name('approve');
                        Route::post('/{id}/reject', [StockMovementRequestController::class, 'reject'])->name('reject');
                    });
                    Route::apiResource('units', UnitController::class)->names('units');
                    Route::apiResource('unit-conversions', UnitConversionController::class)->names('unit-conversions');
                    Route::get('settings', [InventorySettingController::class, 'show'])->name('settings.show');
                    Route::put('settings', [InventorySettingController::class, 'update'])->name('settings.update');

                    Route::prefix('opnames')->name('opnames.')->group(function () {
                        Route::get('/', [StockOpnameController::class, 'index'])->name('index');
                        Route::post('/', [StockOpnameController::class, 'store'])->name('store');
                        Route::get('/{id}', [StockOpnameController::class, 'show'])->whereNumber('id')->name('show');
                        Route::put('/{id}/items', [StockOpnameController::class, 'updateItems'])->whereNumber('id')->name('items.update');
                        Route::post('/{id}/start', [StockOpnameController::class, 'start'])->whereNumber('id')->name('start');
                        Route::post('/{id}/refresh-snapshot', [StockOpnameController::class, 'refreshSnapshot'])->whereNumber('id')->name('refresh-snapshot');
                        Route::post('/{id}/submit', [StockOpnameController::class, 'submit'])->whereNumber('id')->name('submit');
                        Route::post('/{id}/reject', [StockOpnameController::class, 'reject'])->whereNumber('id')->name('reject');
                        Route::post('/{id}/cancel', [StockOpnameController::class, 'cancel'])->whereNumber('id')->name('cancel');
                        Route::post('/{id}/approve', [StockOpnameController::class, 'approve'])->whereNumber('id')->name('approve');
                    });

                    Route::prefix('transfers')->name('transfers.')->group(function () {
                        Route::get('/', [StockTransferController::class, 'index'])->name('index');
                        Route::post('/', [StockTransferController::class, 'store'])->name('store');
                        Route::get('/{id}', [StockTransferController::class, 'show'])->whereNumber('id')->name('show');
                        Route::put('/{id}', [StockTransferController::class, 'update'])->whereNumber('id')->name('update');
                        Route::post('/{id}/dispatch', [StockTransferController::class, 'dispatch'])->whereNumber('id')->name('dispatch');
                        Route::post('/{id}/receive', [StockTransferController::class, 'receive'])->whereNumber('id')->name('receive');
                        Route::post('/{id}/cancel', [StockTransferController::class, 'cancel'])->whereNumber('id')->name('cancel');
                    });
                });
            });

            Route::prefix('reports/inventory')
                ->name('test.v1.backoffice.reports.inventory.')
                ->middleware(['role:admin,manager,inventory'])
                ->group(function () {
                    Route::get('/summary', [InventoryReportController::class, 'summary'])->name('summary');
                    Route::get('/adjustments', [InventoryReportController::class, 'adjustments'])->name('adjustments');
                    Route::get('/waste', [InventoryReportController::class, 'waste'])->name('waste');
                    Route::get('/stock-card', [InventoryReportController::class, 'stockCard'])->name('stock-card');
                    Route::get('/variance', [InventoryReportController::class, 'variance'])->name('variance');
                    Route::get('/export', [InventoryReportController::class, 'export'])->name('export');
                });

            Route::get('reports/inventory-overview', [ReportController::class, 'inventoryOverview'])
                ->name('test.v1.backoffice.reports.inventory-overview');

            /*
            |----------------------------------------------------------------------
            | PURCHASING (PRD-SR-PUR-001 v1)
            |----------------------------------------------------------------------
            */
            Route::prefix('purchasing')->name('test.v1.backoffice.purchasing.')->group(function () {
                Route::prefix('suppliers')->name('suppliers.')->group(function () {
                    Route::get('/', [SupplierController::class, 'index'])->name('index');
                    Route::post('/', [SupplierController::class, 'store'])->middleware('role:admin,manager')->name('store');
                    Route::get('/{id}', [SupplierController::class, 'show'])->whereNumber('id')->name('show');
                    Route::put('/{id}', [SupplierController::class, 'update'])->whereNumber('id')->middleware('role:admin,manager')->name('update');
                    Route::delete('/{id}', [SupplierController::class, 'destroy'])->whereNumber('id')->middleware('role:admin,manager')->name('destroy');
                    Route::put('/{id}/items', [SupplierController::class, 'updateItems'])->whereNumber('id')->middleware('role:admin,manager')->name('items.update');
                });

                Route::middleware('role:admin,manager')->group(function () {
                    Route::prefix('purchase-orders')->name('purchase-orders.')->group(function () {
                        Route::get('/', [PurchaseOrderController::class, 'index'])->name('index');
                        Route::post('/', [PurchaseOrderController::class, 'store'])->name('store');
                        Route::get('/export', [PurchaseOrderController::class, 'export'])->name('export');
                        Route::get('/{id}', [PurchaseOrderController::class, 'show'])->whereNumber('id')->name('show');
                        Route::put('/{id}', [PurchaseOrderController::class, 'update'])->whereNumber('id')->name('update');
                        Route::post('/{id}/issue', [PurchaseOrderController::class, 'issue'])->whereNumber('id')->name('issue');
                        Route::post('/{id}/cancel', [PurchaseOrderController::class, 'cancel'])->whereNumber('id')->name('cancel');
                        Route::post('/{id}/short-close', [PurchaseOrderController::class, 'shortClose'])->whereNumber('id')->name('short-close');
                    });

                    Route::prefix('invoices')->name('invoices.')->group(function () {
                        Route::get('/', [SupplierInvoiceController::class, 'index'])->name('index');
                        Route::post('/', [SupplierInvoiceController::class, 'store'])->name('store');
                        Route::get('/export', [SupplierInvoiceController::class, 'export'])->name('export');
                        Route::get('/{id}', [SupplierInvoiceController::class, 'show'])->whereNumber('id')->name('show');
                        Route::post('/{id}/void', [SupplierInvoiceController::class, 'void'])->whereNumber('id')->name('void');
                        Route::post('/{invoiceId}/payments', [SupplierPaymentController::class, 'store'])->whereNumber('invoiceId')->name('payments.store');
                    });

                    Route::prefix('payments')->name('payments.')->group(function () {
                        Route::get('/', [SupplierPaymentController::class, 'index'])->name('index');
                        Route::post('/', [SupplierPaymentController::class, 'store'])->name('store');
                        Route::get('/{id}', [SupplierPaymentController::class, 'show'])->whereNumber('id')->name('show');
                        Route::post('/{id}/void', [SupplierPaymentController::class, 'void'])->whereNumber('id')->name('void');
                    });

                    Route::prefix('ap-aging')->name('ap-aging.')->group(function () {
                        Route::get('/', [ApAgingController::class, 'index'])->name('index');
                        Route::get('/export', [ApAgingController::class, 'export'])->name('export');
                    });
                });

                Route::get('receivable-pos', [GoodsReceiptController::class, 'receivablePos'])->name('receivable-pos.index');

                Route::prefix('goods-receipts')->name('goods-receipts.')->group(function () {
                    Route::get('/', [GoodsReceiptController::class, 'index'])->name('index');
                    Route::post('/', [GoodsReceiptController::class, 'store'])->name('store');
                    Route::get('/{id}', [GoodsReceiptController::class, 'show'])->whereNumber('id')->name('show');
                    Route::put('/{id}', [GoodsReceiptController::class, 'update'])->whereNumber('id')->name('update');
                    Route::post('/{id}/post', [GoodsReceiptController::class, 'post'])->whereNumber('id')->name('post');
                    Route::post('/{id}/cancel', [GoodsReceiptController::class, 'cancel'])->whereNumber('id')->name('cancel');
                });
            });

            /*
            |----------------------------------------------------------------------
            | OFFLINE SYNC REVIEW QUEUE & DEVICES (Load Testing)
            |----------------------------------------------------------------------
            */
            Route::prefix('offline-sync')
                ->name('test.v1.backoffice.offline-sync.')
                ->middleware('role:admin,manager')
                ->group(function () {
                    Route::prefix('devices')->name('devices.')->group(function () {
                        Route::get('/', [BackOfficeOfflineSyncController::class, 'devices'])->name('index');
                        Route::post('/{id}/deactivate', [BackOfficeOfflineSyncController::class, 'deactivateDevice'])
                            ->whereNumber('id')
                            ->name('deactivate');
                    });

                    Route::prefix('issues')->name('issues.')->group(function () {
                        Route::get('/', [BackOfficeOfflineSyncController::class, 'issues'])->name('index');
                        Route::post('/{id}/retry-stock-deduction', [BackOfficeOfflineSyncController::class, 'retryStockDeduction'])
                            ->whereNumber('id')
                            ->name('retry-stock-deduction');
                        Route::post('/{id}/resolve', [BackOfficeOfflineSyncController::class, 'resolveIssue'])
                            ->whereNumber('id')
                            ->name('resolve');
                    });
                });

            /*
            |----------------------------------------------------------------------
            | CATALOG MANAGEMENT AREA (Load Testing)
            |----------------------------------------------------------------------
            | Mirrors api.php: Inventory may read, only Admin/Manager may write.
            */
            Route::prefix('catalog')->name('test.v1.backoffice.catalog.')->group(function () {

                // ==========================================
                // CATALOG SETTINGS (food cost target)
                // ==========================================
                Route::get('settings', [CatalogSettingController::class, 'show'])->name('settings.show');
                Route::put('settings', [CatalogSettingController::class, 'update'])->name('settings.update');

                // ==========================================
                // RECIPE OVERVIEW (HPP and margin per variant)
                // ==========================================
                Route::get('recipes', [RecipeOverviewController::class, 'index'])->name('recipes.index');

                Route::post('modifier-simulations', [ModifierSimulationController::class, 'store'])
                    ->name('modifier-simulations.store');

                Route::prefix('modifier-groups')->name('modifier-groups.')->group(function () {
                    Route::get('/', [ModifierGroupController::class, 'index'])->name('index');
                    Route::post('/', [ModifierGroupController::class, 'store'])->name('store');
                    Route::get('/{group}', [ModifierGroupController::class, 'show'])->whereNumber('group')->name('show');
                    Route::put('/{group}', [ModifierGroupController::class, 'update'])->whereNumber('group')->name('update');
                    Route::delete('/{group}', [ModifierGroupController::class, 'destroy'])->whereNumber('group')->name('destroy');
                    Route::post('/{group}/options', [ModifierOptionController::class, 'store'])->whereNumber('group')->name('options.store');
                });

                Route::prefix('modifier-options/{option}')
                    ->name('modifier-options.')
                    ->whereNumber('option')
                    ->group(function () {
                        Route::put('/', [ModifierOptionController::class, 'update'])->name('update');
                        Route::delete('/', [ModifierOptionController::class, 'destroy'])->name('destroy');
                        Route::put('/outlet-settings', [ModifierOptionController::class, 'updateOutletSettings'])->name('outlet-settings.update');
                        Route::get('/rules', [ModifierRuleController::class, 'index'])->name('rules.index');
                        Route::put('/rules', [ModifierRuleController::class, 'update'])->name('rules.update');
                    });

                Route::prefix('products/{product}/modifier-groups')
                    ->name('products.modifier-groups.')
                    ->whereNumber('product')
                    ->group(function () {
                        Route::get('/', [ProductModifierGroupController::class, 'index'])->name('index');
                        Route::put('/', [ProductModifierGroupController::class, 'update'])->name('update');
                    });

                // ==========================================
                // PRODUCT CATEGORIES
                // ==========================================
                Route::prefix('product-categories')->name('product-categories.')->group(function () {
                    Route::get('/', [ProductCategoryController::class, 'index'])->name('index');
                    Route::post('/', [ProductCategoryController::class, 'store'])->name('store');
                    Route::get('/{id}', [ProductCategoryController::class, 'show'])->whereNumber('id')->name('show');
                    Route::put('/{id}', [ProductCategoryController::class, 'update'])->whereNumber('id')->name('update');
                    Route::delete('/{id}', [ProductCategoryController::class, 'destroy'])->whereNumber('id')->name('destroy');
                });

                // ==========================================
                // PRODUCTS
                // ==========================================
                Route::prefix('products')->name('products.')->group(function () {
                    Route::get('/', [ProductController::class, 'index'])->name('index');
                    Route::post('/', [ProductController::class, 'store'])->name('store');
                    Route::get('/{id}', [ProductController::class, 'show'])->whereNumber('id')->name('show');
                    Route::put('/{id}', [ProductController::class, 'update'])->whereNumber('id')->name('update');
                    Route::delete('/{id}', [ProductController::class, 'destroy'])->whereNumber('id')->name('destroy');
                    Route::post('/{id}/image', [ProductController::class, 'storeImage'])->whereNumber('id')->name('image.store');
                    Route::delete('/{id}/image', [ProductController::class, 'destroyImage'])->whereNumber('id')->name('image.destroy');
                });

                // ==========================================
                // PRODUCT VARIANTS
                // ==========================================
                Route::prefix('products/{product}/variants')
                    ->name('products.variants.')
                    ->where(['product' => '[0-9]+'])
                    ->group(function () {
                        Route::get('/', [ProductVariantController::class, 'index'])->name('index');
                        Route::post('/', [ProductVariantController::class, 'store'])->name('store');
                        Route::put('/{variant}', [ProductVariantController::class, 'update'])->whereNumber('variant')->name('update');
                        Route::delete('/{variant}', [ProductVariantController::class, 'destroy'])->whereNumber('variant')->name('destroy');
                    });

                // ==========================================
                // OUTLET VARIANT SETTINGS (price & availability)
                // ==========================================
                Route::put('variants/{variant}/outlet-settings', [OutletProductVariantController::class, 'update'])
                    ->whereNumber('variant')
                    ->name('variants.outlet-settings.update');

                // ==========================================
                // SALES CHANNELS & OUTLET CONFIGURATION
                // ==========================================
                Route::middleware('role:admin,manager')->group(function () {
                    Route::prefix('sales-channels')->name('sales-channels.')->group(function () {
                        Route::get('/', [SalesChannelController::class, 'index'])->name('index');
                        Route::post('/', [SalesChannelController::class, 'store'])->name('store');
                        Route::get('/{channel}', [SalesChannelController::class, 'show'])->whereNumber('channel')->name('show');
                        Route::put('/{channel}', [SalesChannelController::class, 'update'])->whereNumber('channel')->name('update');
                        Route::delete('/{channel}', [SalesChannelController::class, 'destroy'])->whereNumber('channel')->name('destroy');

                        Route::get('/{channel}/outlet-settings', [OutletSalesChannelController::class, 'show'])
                            ->whereNumber('channel')
                            ->name('outlet-settings.show');
                        Route::put('/{channel}/outlet-settings', [OutletSalesChannelController::class, 'update'])
                            ->whereNumber('channel')
                            ->name('outlet-settings.update');

                        Route::prefix('{channel}/variant-prices')
                            ->name('variant-prices.')
                            ->whereNumber('channel')
                            ->group(function () {
                                Route::get('/', [ChannelVariantPriceController::class, 'index'])->name('index');
                                Route::put('/{variant}', [ChannelVariantPriceController::class, 'update'])->whereNumber('variant')->name('update');
                                Route::patch('/{variant}/availability', [ChannelVariantPriceController::class, 'updateAvailability'])->whereNumber('variant')->name('availability.update');
                            });

                        Route::prefix('{channel}/modifier-prices')
                            ->name('modifier-prices.')
                            ->whereNumber('channel')
                            ->group(function () {
                                Route::get('/', [ChannelModifierPriceController::class, 'index'])->name('index');
                                Route::put('/{option}', [ChannelModifierPriceController::class, 'update'])->whereNumber('option')->name('update');
                                Route::patch('/{option}/availability', [ChannelModifierPriceController::class, 'updateAvailability'])->whereNumber('option')->name('availability.update');
                            });

                        Route::prefix('{channel}/bulk-pricing')
                            ->name('bulk-pricing.')
                            ->whereNumber('channel')
                            ->group(function () {
                                Route::post('/simulate', [ChannelBulkPricingController::class, 'simulate'])->name('simulate');
                                Route::post('/', [ChannelBulkPricingController::class, 'execute'])->name('execute');
                            });
                    });
                });

                // ==========================================
                // VARIANT RECIPE / BOM
                // ==========================================
                Route::prefix('variants/{variant}/recipe')
                    ->name('variants.recipe.')
                    ->whereNumber('variant')
                    ->group(function () {
                        Route::get('/', [VariantRecipeController::class, 'show'])->name('show');
                        Route::post('/preview', [VariantRecipeController::class, 'preview'])->name('preview');
                        Route::put('/', [VariantRecipeController::class, 'update'])->name('update');
                        Route::delete('/', [VariantRecipeController::class, 'destroy'])->name('destroy');
                        Route::post('/copy', [VariantRecipeController::class, 'copy'])->name('copy');

                        // Append-only revision history (newest first) and one snapshot+diff.
                        Route::prefix('revisions')->name('revisions.')->group(function () {
                            Route::get('/', [RecipeRevisionController::class, 'index'])->name('index');
                            Route::get('/{revision}', [RecipeRevisionController::class, 'show'])
                                ->whereNumber('revision')
                                ->name('show');
                        });
                    });

            });

        });

    /*
    |--------------------------------------------------------------------------
    | 3b. CONSOLIDATED MULTI-OUTLET REPORTS (PRD-SR-MOU-002)
    |--------------------------------------------------------------------------
    | Deliberately outside `outlet.context`: cross-outlet reports must not be
    | blocked by a missing or inactive X-Outlet-Id header.
    */
    Route::middleware(['auth:sanctum', 'active'])
        ->prefix('backoffice/reports/consolidated')
        ->name('test.v1.backoffice.reports.consolidated.')
        ->group(function () {
            Route::middleware('role:admin,manager')->group(function () {
                Route::get('/sales', [ConsolidatedReportController::class, 'sales'])->name('sales');
                Route::get('/sales/export', [ConsolidatedReportController::class, 'salesExport'])
                    ->name('sales.export');
            });

            Route::middleware('role:admin,manager,inventory')->group(function () {
                Route::get('/inventory', [ConsolidatedReportController::class, 'inventory'])->name('inventory');
                Route::get('/inventory/export', [ConsolidatedReportController::class, 'inventoryExport'])
                    ->name('inventory.export');
            });
        });

    /*
    |--------------------------------------------------------------------------
    | 3c. INTERNAL OPERATIONAL HEALTH (Load Testing, No Throttle)
    |--------------------------------------------------------------------------
    */
    Route::middleware(['auth:sanctum', 'active', 'role:admin'])
        ->prefix('backoffice/ops')
        ->name('test.v1.backoffice.ops.')
        ->group(function () {
            Route::get('/health', BackOfficeOpsHealthController::class)->name('health');
        });

    /*
    |--------------------------------------------------------------------------
    | 4. PROTECTED POS ROUTES (Load Testing)
    |--------------------------------------------------------------------------
    | Main POS Gateway tanpa throttle.
    | Role guard tetap dipertahankan.
    */
    Route::middleware(['auth:sanctum', 'active', 'role:admin,manager,cashier'])
        ->prefix('pos')
        ->group(function () {

            // ==========================================
            // POS SECURITY & LOCK SCREEN
            // ==========================================
            Route::post('/auth/verify-pin', VerifyPinController::class)
                ->name('test.v1.pos.auth.verify-pin');

            // ==========================================
            // MASTER SHIFT (Read-Only untuk POS)
            // ==========================================
            Route::get('/master-shifts', [PosShiftController::class, 'active'])
                ->name('test.v1.pos.master-shifts.active');

            /*
            |----------------------------------------------------------------------
            | CASHIER SHIFT SESSION MODULE
            |----------------------------------------------------------------------
            */
            Route::prefix('shifts')->name('test.v1.pos.shifts.')->group(function () {

                Route::get('/current', [CashierShiftController::class, 'current'])
                    ->name('current');
                Route::get('/current/cash-movements', [CashierShiftController::class, 'cashMovements'])
                    ->name('cash-movements.index');
                Route::post('/current/cash-movements', [CashierShiftController::class, 'storeCashMovement'])
                    ->name('cash-movements.store');
                Route::post('/current/cash-movements/{movement}/reverse', [CashierShiftController::class, 'reverseCashMovement'])
                    ->whereNumber('movement')
                    ->name('cash-movements.reverse');
                Route::post('/current/x-report', [CashierShiftController::class, 'xReport'])
                    ->name('x-report');

                Route::post('/start', [CashierShiftController::class, 'start'])
                    ->name('start');
                Route::post('/{id}/close', [CashierShiftController::class, 'close'])
                    ->whereNumber('id')
                    ->name('close');
                Route::post('/{id}/handover', [CashierShiftController::class, 'handover'])
                    ->whereNumber('id')
                    ->name('handover');

                Route::get('/{shift}/z-report', [CashierShiftController::class, 'zReport'])
                    ->whereNumber('shift')
                    ->name('z-report');
                Route::post('/{shift}/closing-note', [CashierShiftController::class, 'closingNote'])
                    ->whereNumber('shift')
                    ->name('closing-note');

            });

            // ==========================================
            // REMOTE PAYMENT LINKS (off-shift, PRD-SR-PAY-003 v1.1)
            // ==========================================
            Route::middleware(['outlet.context'])->prefix('payment-links')->name('test.v1.pos.payment-links.')->group(function () {
                Route::get('/channels', [PosPaymentLinkController::class, 'channels'])->name('channels');
                Route::get('/', [PosPaymentLinkController::class, 'index'])->name('index');
                Route::post('/', [PosPaymentLinkController::class, 'store'])->name('store');
                Route::get('/{id}', [PosPaymentLinkController::class, 'show'])->whereNumber('id')->name('show');
                Route::get('/{id}/events', [PosPaymentLinkController::class, 'events'])->whereNumber('id')->name('events');
                Route::post('/{id}/cancel', [PosPaymentLinkController::class, 'cancel'])->whereNumber('id')->name('cancel');
                Route::post('/{id}/reissue', [PosPaymentLinkController::class, 'reissue'])->whereNumber('id')->name('reissue');
            });

            // ==========================================
            // SELF ORDER CASHIER QUEUE (PRD-SR-SO-001)
            // ==========================================
            Route::prefix('self-orders')->name('test.v1.pos.self-orders.')->middleware('pos.shift')->group(function () {
                Route::get('/', [PosSelfOrderController::class, 'index'])
                    ->name('index');
                Route::post('/{id}/confirm', [PosSelfOrderController::class, 'confirm'])
                    ->whereNumber('id')
                    ->name('confirm');
                Route::post('/{id}/reject', [PosSelfOrderController::class, 'reject'])
                    ->whereNumber('id')
                    ->name('reject');
            });

            Route::prefix('orders')->name('test.v1.pos.orders.')->group(function () {
                Route::post('/quote', [PosOrderController::class, 'quote'])
                    ->middleware('pos.shift')
                    ->name('quote');
                Route::post('/', [PosOrderController::class, 'store'])
                    ->middleware('pos.shift')
                    ->name('store');
                Route::get('/', [PosOrderController::class, 'index'])
                    ->middleware('pos.shift')
                    ->name('index');
                Route::get('/partially-paid', [PosOrderPaymentController::class, 'partiallyPaid'])
                    ->middleware('pos.shift')
                    ->name('partially-paid');
                Route::post('/{order}/payments', [PosOrderPaymentController::class, 'store'])
                    ->whereNumber('order')
                    ->middleware('pos.shift')
                    ->name('payments.store');
                Route::post('/{order}/payments/cancel-session', [PosOrderPaymentController::class, 'cancelSession'])
                    ->whereNumber('order')
                    ->middleware('pos.shift')
                    ->name('payments.cancel-session');
                Route::get('/{order}', [PosOrderController::class, 'show'])
                    ->whereNumber('order')
                    ->middleware('pos.shift')
                    ->name('show');
            });

            // ==========================================
            // OFFLINE-FIRST OUTBOX (Load Testing)
            // ==========================================
            Route::post('/offline/devices/register', [PosOfflineController::class, 'registerDevice'])
                ->middleware('pos.shift')
                ->name('test.v1.pos.offline.devices.register');
            Route::get('/offline-bootstrap', [PosOfflineController::class, 'bootstrap'])
                ->middleware('pos.shift')
                ->name('test.v1.pos.offline.bootstrap');
            Route::post('/sync/orders', [PosOfflineController::class, 'syncOrders'])
                ->name('test.v1.pos.sync.orders');

            Route::prefix('dining-areas')->name('test.v1.pos.dining-areas.')->middleware('pos.shift')->group(function () {
                Route::get('/', [DiningController::class, 'areas'])->name('index');
            });

            Route::prefix('open-bills')->name('test.v1.pos.open-bills.')->middleware('pos.shift')->group(function () {
                Route::get('/', [DiningController::class, 'index'])->name('index');
                Route::post('/', [DiningController::class, 'store'])->name('store');
                Route::get('/{id}', [DiningController::class, 'show'])->whereNumber('id')->name('show');
                Route::post('/{id}/items', [DiningController::class, 'storeItem'])->whereNumber('id')->name('items.store');
                Route::put('/{id}/items/{item}', [DiningController::class, 'updateItem'])->whereNumber('id')->whereNumber('item')->name('items.update');
                Route::delete('/{id}/items/{item}', [DiningController::class, 'destroyItem'])->whereNumber('id')->whereNumber('item')->name('items.destroy');
                Route::post('/{id}/rounds/fire', [DiningController::class, 'fire'])->whereNumber('id')->name('rounds.fire');
                Route::post('/{id}/items/{item}/void', [DiningController::class, 'voidItem'])->whereNumber('id')->whereNumber('item')->name('items.void');
                Route::post('/{id}/move-table', [DiningController::class, 'moveTable'])->whereNumber('id')->name('move-table');
                Route::post('/{id}/merge', [DiningController::class, 'merge'])->whereNumber('id')->name('merge');
                Route::post('/{id}/split', [DiningController::class, 'split'])->whereNumber('id')->name('split');
                Route::post('/{id}/equal-split', [DiningController::class, 'equalSplit'])->whereNumber('id')->name('equal-split');
                Route::post('/{id}/move-group', [DiningController::class, 'moveGroup'])->whereNumber('id')->name('move-group');
                Route::post('/{id}/print-proforma', [DiningController::class, 'printProforma'])->whereNumber('id')->name('print-proforma');
                Route::post('/{id}/cancel', [DiningController::class, 'cancel'])->whereNumber('id')->name('cancel');
                Route::post('/{id}/quote', [DiningController::class, 'quote'])->whereNumber('id')->name('quote');
                Route::post('/{id}/settle', [DiningController::class, 'settle'])->whereNumber('id')->name('settle');
            });

            Route::prefix('payment-intents')->name('test.v1.pos.payment-intents.')->middleware('pos.shift')->group(function () {
                Route::post('/', [PaymentIntentController::class, 'store'])->name('store');
                Route::get('/{uuid}', [PaymentIntentController::class, 'show'])->name('show');
                Route::post('/{uuid}/refresh', [PaymentIntentController::class, 'refresh'])->name('refresh');
                Route::post('/{uuid}/cancel', [PaymentIntentController::class, 'cancel'])->name('cancel');
            });

            Route::prefix('catalog')->name('catalog.')
                ->middleware('pos.shift')
                ->group(function () {
                    Route::get('/channels', [PosCatalogController::class, 'channels'])->name('channels');
                    Route::get('/categories', [PosCatalogController::class, 'categories'])->name('categories');
                    Route::get('/', [PosCatalogController::class, 'index'])->name('index');
                });

            // ==========================================
            // THERMAL PRINTING (PRD-SR-PRT-001)
            // ==========================================
            Route::prefix('printing')->name('test.v1.pos.printing.')->middleware('pos.shift')->group(function () {
                Route::get('/config', [PosPrintingController::class, 'config'])->name('config');
                Route::post('/open-drawer', [PosPrintingController::class, 'openDrawer'])->name('open-drawer');
            });

            Route::prefix('print-jobs')->name('test.v1.pos.print-jobs.')->group(function () {
                Route::post('/', [PosPrintingController::class, 'store'])->name('store');
                Route::post('/{id}/result', [PosPrintingController::class, 'result'])->whereNumber('id')->name('result');
                Route::post('/{id}/reprint', [PosPrintingController::class, 'reprint'])->whereNumber('id')->name('reprint');
                Route::post('/{id}/open-drawer', [PosPrintingController::class, 'openDrawerForJob'])->whereNumber('id')->name('open-drawer');
            });

            // ==========================================
            // ACTIVE CASHIERS (For Shift Handover Dropdown)
            // ==========================================
            Route::get('/active-cashiers', [UserController::class, 'getActiveCashiers'])
                ->name('test.v1.pos.active-cashiers');

        });

    /*
    |--------------------------------------------------------------------------
    | 4b. POS KDS DISPLAY ROUTES (Load Testing)
    |--------------------------------------------------------------------------
    */
    Route::middleware(['auth:sanctum', 'active', 'role:admin,manager,kitchen,cashier', 'outlet.context'])
        ->prefix('pos/kds')
        ->name('test.v1.pos.kds.')
        ->group(function () {
            Route::get('/stations', [PosKdsController::class, 'stations'])->name('stations');
            Route::get('/tickets', [PosKdsController::class, 'tickets'])->name('tickets');
            Route::get('/expo', [PosKdsController::class, 'expo'])->name('expo');

            Route::middleware('role:admin,manager,kitchen')->group(function () {
                Route::post('/tickets/{ticket}/items/{item}/status', [PosKdsController::class, 'itemStatus'])
                    ->whereNumber('ticket')->whereNumber('item')->name('tickets.items.status');
                Route::post('/tickets/{ticket}/status', [PosKdsController::class, 'ticketStatus'])
                    ->whereNumber('ticket')->name('tickets.status');
                Route::post('/tickets/{ticket}/items/{item}/ack-void', [PosKdsController::class, 'ackVoid'])
                    ->whereNumber('ticket')->whereNumber('item')->name('tickets.items.ack-void');
                Route::post('/expo/bump-group', [PosKdsController::class, 'bumpGroup'])->name('expo.bump-group');
            });
        });

});
