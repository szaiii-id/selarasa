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

Route::prefix('v1')->group(function () {

    /*
    |--------------------------------------------------------------------------
    | 0. PUBLIC PAYMENT GATEWAY WEBHOOKS (PRD-SR-PAY-003 §6)
    |--------------------------------------------------------------------------
    | No Sanctum/session/CSRF; each provider adapter verifies the signature
    | over the raw body for the resolved credential profile.
    */
    Route::middleware('throttle:payment-webhook')
        ->prefix('webhooks/payments')
        ->name('api.v1.webhooks.payments.')
        ->group(function () {

            Route::post('/{provider}', [WebhookController::class, 'receive'])
                ->name('receive');

            Route::post('/{provider}/{profile}', [WebhookController::class, 'receiveWithProfile'])
                ->name('receive.profile');

        });

    /*
    |--------------------------------------------------------------------------
    | 0b. PUBLIC PAYMENT LINK PAGE (PRD-SR-PAY-003 v1.1)
    |--------------------------------------------------------------------------
    | Token possession authorizes only the matching payment link. No Sanctum
    | session/CSRF; dedicated rate limits guard reads and channel initiation.
    */
    Route::prefix('public/pay')
        ->name('api.v1.public.pay.')
        ->middleware([PublicPaySecurityHeaders::class, RejectCardDataFields::class])
        ->group(function () {
            Route::get('/{token}', [PublicPaymentLinkController::class, 'show'])
                ->middleware('throttle:public-pay-read')->name('show');
            Route::post('/{token}/intents', [PublicPaymentLinkController::class, 'initiate'])
                ->middleware('throttle:public-pay-initiate')->name('intents.store');
            Route::post('/{token}/select-channel', [PublicPaymentLinkController::class, 'initiate'])
                ->middleware('throttle:public-pay-initiate')->name('select-channel');
            Route::get('/{token}/intents/{uuid}', [PublicPaymentLinkController::class, 'intent'])
                ->whereUuid('uuid')->middleware('throttle:public-pay-read')->name('intents.show');
            Route::post('/{token}/intents/{uuid}/refresh', [PublicPaymentLinkController::class, 'refresh'])
                ->whereUuid('uuid')->middleware('throttle:public-pay-read')->name('intents.refresh');
            Route::post('/{token}/intents/{uuid}/cancel', [PublicPaymentLinkController::class, 'cancel'])
                ->whereUuid('uuid')->middleware('throttle:public-pay-initiate')->name('intents.cancel');
            Route::delete('/{token}/intents/{uuid}', [PublicPaymentLinkController::class, 'cancel'])
                ->whereUuid('uuid')->middleware('throttle:public-pay-initiate')->name('intents.destroy');
            Route::post('/{token}/payment-intents', [PublicPaymentLinkController::class, 'initiate'])
                ->middleware('throttle:public-pay-initiate')->name('payment-intents.store');
            Route::get('/{token}/intents/{uuid}/status', [PublicPaymentLinkController::class, 'intent'])
                ->whereUuid('uuid')->middleware('throttle:public-pay-read')->name('intents.status');
            Route::post('/{token}/channel', [PublicPaymentLinkController::class, 'initiate'])
                ->middleware('throttle:public-pay-initiate')->name('channel.select');
        });

    /*
    |--------------------------------------------------------------------------
    | 0c. PUBLIC TABLE QR SELF-ORDER (PRD-SR-SO-001 v1.1)
    |--------------------------------------------------------------------------
    | Token possession authorizes only the table menu and guest requests made
    | with that QR token. No Sanctum session/CSRF; dedicated rate limits guard
    | reads and submissions.
    */
    Route::prefix('public/self-order')
        ->name('api.v1.public.self-order.')
        ->middleware([PublicPaySecurityHeaders::class, RejectCardDataFields::class])
        ->group(function () {
            Route::get('/{token}', [PublicSelfOrderController::class, 'show'])
                ->middleware('throttle:public-self-order-read')->name('show');
            Route::get('/{token}/menu', [PublicSelfOrderController::class, 'menu'])
                ->middleware('throttle:public-self-order-read')->name('menu');
            Route::post('/{token}/quote', [PublicSelfOrderController::class, 'quote'])
                ->middleware('throttle:public-self-order-read')->name('quote');
            Route::post('/{token}/requests', [PublicSelfOrderController::class, 'submit'])
                ->middleware('throttle:public-self-order-submit')->name('requests.store');
            Route::get('/{token}/requests/{trackingToken}', [PublicSelfOrderController::class, 'status'])
                ->where('trackingToken', '[A-Za-z0-9_-]{32,128}')
                ->middleware('throttle:public-self-order-tracking')->name('requests.show');
            Route::post('/{token}/requests/{trackingToken}/cancel', [PublicSelfOrderController::class, 'cancel'])
                ->where('trackingToken', '[A-Za-z0-9_-]{32,128}')
                ->middleware('throttle:public-self-order-tracking')->name('requests.cancel');
            Route::delete('/{token}/requests/{trackingToken}', [PublicSelfOrderController::class, 'cancel'])
                ->where('trackingToken', '[A-Za-z0-9_-]{32,128}')
                ->middleware('throttle:public-self-order-tracking')->name('requests.destroy.alias');
            Route::post('/{token}/orders', [PublicSelfOrderController::class, 'submit'])
                ->middleware('throttle:public-self-order-submit')->name('orders.store.alias');
            Route::get('/{token}/orders/{trackingToken}', [PublicSelfOrderController::class, 'status'])
                ->where('trackingToken', '[A-Za-z0-9_-]{32,128}')
                ->middleware('throttle:public-self-order-tracking')->name('orders.show.alias');
            Route::post('/{token}/orders/{trackingToken}/cancel', [PublicSelfOrderController::class, 'cancel'])
                ->where('trackingToken', '[A-Za-z0-9_-]{32,128}')
                ->middleware('throttle:public-self-order-tracking')->name('orders.cancel.alias');
        });

    /*
    |--------------------------------------------------------------------------
    | 1. PUBLIC AUTHENTICATION ROUTES (Separate Endpoints for Role Validation)
    |--------------------------------------------------------------------------
    | These endpoints strictly validate credentials and roles BEFORE creating
    | an authenticated session/cookie.
    */
    Route::middleware('throttle:auth-strict')->group(function () {

        Route::post('/backoffice/auth/login', BackOfficeLoginController::class)
            ->name('api.v1.backoffice.auth.login');

        Route::post('/pos/auth/login', PosLoginController::class)
            ->name('api.v1.pos.auth.login');

    });

    /*
    |--------------------------------------------------------------------------
    | 2. PROTECTED SHARED AUTH ROUTES (Accessible by Both POS & Back-Office)
    |--------------------------------------------------------------------------
    | Requires an authenticated Sanctum session and an active user account.
    */
    Route::middleware(['auth:sanctum', 'active', 'throttle:api'])->group(function () {

        Route::prefix('auth')->group(function () {

            Route::get('/me', MeController::class)->name('api.v1.auth.me');
            Route::post('/logout', LogoutController::class)->name('api.v1.auth.logout');

        });

    });

    /*
    |--------------------------------------------------------------------------
    | 3. PROTECTED BACK-OFFICE ROUTES
    |--------------------------------------------------------------------------
    | Main Back-Office Gateway:
    | Only Admin, Manager, and Inventory roles can enter this area.
    | Cashiers will be automatically denied access (403 Forbidden).
    */
    Route::middleware(['auth:sanctum', 'active', 'throttle:api', 'role:admin,manager,inventory', 'outlet.context'])
        ->prefix('backoffice')
        ->group(function () {

            /*
            |----------------------------------------------------------------------
            | HR & OPERATIONS RESTRICTED AREA
            |----------------------------------------------------------------------
            | Only Admin and Manager are permitted in this module.
            | Inventory will be denied.
            */
            Route::middleware(['role:admin,manager'])->group(function () {

                // ==========================================
                // USER MANAGEMENT
                // ==========================================
                Route::prefix('users')->name('api.v1.backoffice.users.')->group(function () {
                    Route::patch('/{user}/deactivate', [UserController::class, 'deactivate'])->name('deactivate');
                    Route::patch('/{user}/activate', [UserController::class, 'activate'])->name('activate');
                });
                Route::apiResource('users', UserController::class)->names('api.v1.backoffice.users');

                Route::prefix('users/{user}/outlets')->name('api.v1.backoffice.users.outlets.')->group(function () {
                    Route::get('/', [UserController::class, 'showOutlets'])->name('show');
                    Route::put('/', [UserController::class, 'updateOutlets'])->name('update');
                });

                // ==========================================
                // OUTLET MANAGEMENT (MASTER)
                // ==========================================
                Route::prefix('outlets')->name('api.v1.backoffice.outlets.')->group(function () {
                    Route::get('/', [OutletController::class, 'index'])->name('index');
                    Route::get('/{outlet}', [OutletController::class, 'show'])->whereNumber('outlet')->name('show');
                    Route::post('/', [OutletController::class, 'store'])->middleware('role:admin')->name('store');
                    Route::put('/{outlet}', [OutletController::class, 'update'])->whereNumber('outlet')->middleware('role:admin')->name('update');
                });

                // ==========================================
                // SHIFT MANAGEMENT (MASTER DATA)
                // ==========================================
                Route::prefix('shifts')->name('api.v1.backoffice.shifts.')->group(function () {
                    // Custom route for dropdowns (must be placed before apiResource to prevent {shift} parameter conflict)
                    Route::get('/active', [ShiftController::class, 'active'])->name('active');
                });
                Route::apiResource('shifts', ShiftController::class)
                    ->except(['show'])
                    ->names('api.v1.backoffice.shifts');

                // ==========================================
                // CASHIER SHIFT MONITORING & FORCE CLOSE
                // ==========================================
                Route::prefix('cashier-shifts')->name('api.v1.backoffice.cashier-shifts.')->group(function () {
                    // Static paths first: they must never be captured by {id}.
                    Route::get('/reconciliation-settings', [BackOfficeCashierShiftController::class, 'showSettings'])
                        ->name('reconciliation-settings.show');
                    Route::put('/reconciliation-settings', [BackOfficeCashierShiftController::class, 'updateSettings'])
                        ->name('reconciliation-settings.update');

                    Route::get('/', [BackOfficeCashierShiftController::class, 'index'])->name('index');
                    Route::get('/{id}/cash-movements', [BackOfficeCashierShiftController::class, 'cashMovements'])->whereNumber('id')->name('cash-movements.index');
                    Route::post('/{id}/cash-movements', [BackOfficeCashierShiftController::class, 'storeCashMovement'])->whereNumber('id')->name('cash-movements.store');
                    Route::get('/{id}/x-report', [BackOfficeCashierShiftController::class, 'xReport'])->whereNumber('id')->name('x-report');
                    Route::get('/{id}/z-report', [BackOfficeCashierShiftController::class, 'zReport'])->whereNumber('id')->name('z-report');
                    Route::post('/{id}/force-close', [BackOfficeCashierShiftController::class, 'forceClose'])->whereNumber('id')->name('force-close');
                    Route::post('/{id}/reconcile', [BackOfficeCashierShiftController::class, 'reconcile'])->whereNumber('id')->name('reconcile');
                    Route::post('/{id}/closing-note', [BackOfficeCashierShiftController::class, 'closingNote'])->whereNumber('id')->name('closing-note');
                });

                // ==========================================
                // DINING & OPEN BILL MONITORING
                // ==========================================
                Route::prefix('dining-areas')->name('api.v1.backoffice.dining-areas.')->group(function () {
                    Route::get('/', [BackOfficeDiningAreaController::class, 'index'])->name('index');
                    Route::post('/', [BackOfficeDiningAreaController::class, 'store'])->name('store');
                    Route::put('/{area}', [BackOfficeDiningAreaController::class, 'update'])->whereNumber('area')->name('update');
                });

                Route::prefix('dining-tables')->name('api.v1.backoffice.dining-tables.')->group(function () {
                    Route::get('/', [BackOfficeDiningTableController::class, 'index'])->name('index');
                    Route::post('/', [BackOfficeDiningTableController::class, 'store'])->name('store');
                    Route::put('/{table}', [BackOfficeDiningTableController::class, 'update'])->whereNumber('table')->name('update');
                });

                Route::prefix('dining')->name('api.v1.backoffice.dining.')->group(function () {
                    Route::get('/settings', [BackOfficeDiningSettingController::class, 'show'])->name('settings.show');
                    Route::put('/settings', [BackOfficeDiningSettingController::class, 'update'])
                        ->middleware('role:admin')
                        ->name('settings.update');
                });

                // ==========================================
                // SELF ORDER QR, SETTINGS & HISTORY (PRD-SR-SO-001)
                // ==========================================
                Route::prefix('self-order')->name('api.v1.backoffice.self-order.')->group(function () {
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

                Route::get('open-bill-events', [BackOfficeOpenBillController::class, 'events'])
                    ->name('api.v1.backoffice.open-bill-events.index');
                Route::prefix('open-bills')->name('api.v1.backoffice.open-bills.')->group(function () {
                    Route::get('/', [BackOfficeOpenBillController::class, 'index'])->name('index');
                    Route::get('/{id}', [BackOfficeOpenBillController::class, 'show'])->whereNumber('id')->name('show');
                    Route::post('/{id}/force-cancel', [BackOfficeOpenBillController::class, 'forceCancel'])
                        ->whereNumber('id')
                        ->name('force-cancel');
                });

                // ==========================================
                // REPORTS & ANALYTICS
                // ==========================================
                Route::prefix('reports')->name('api.v1.backoffice.reports.')->group(function () {
                    Route::middleware(['role:admin,manager'])->group(function () {
                        Route::get('/dashboard', [ReportController::class, 'dashboard'])->name('dashboard');
                        Route::get('/sales', [ReportController::class, 'sales'])->name('sales');
                        Route::get('/products', [ReportController::class, 'products'])->name('products');
                        Route::get('/shifts', [ReportController::class, 'shifts'])->name('shifts');
                        Route::get('/{type}/export', [ReportController::class, 'export'])
                            ->whereIn('type', ['sales', 'products', 'shifts'])
                            ->middleware('throttle:report-export')
                            ->name('export');
                    });
                });

                // ==========================================
                // PAYMENT SETTINGS
                // ==========================================
                Route::prefix('payments')->name('api.v1.backoffice.payments.')->group(function () {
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
                    ->name('api.v1.backoffice.payments.remote-channels.index');

                Route::prefix('payment-links')->name('api.v1.backoffice.payment-links.')->group(function () {
                    Route::get('/channels', [BackOfficePaymentLinkController::class, 'channels'])->name('channels');
                    Route::get('/', [BackOfficePaymentLinkController::class, 'index'])->name('index');
                    Route::post('/', [BackOfficePaymentLinkController::class, 'store'])->name('store');
                    Route::get('/{id}', [BackOfficePaymentLinkController::class, 'show'])->whereNumber('id')->name('show');
                    Route::get('/{id}/events', [BackOfficePaymentLinkController::class, 'events'])->whereNumber('id')->name('events');
                    Route::post('/{id}/cancel', [BackOfficePaymentLinkController::class, 'cancel'])->whereNumber('id')->name('cancel');
                    Route::post('/{id}/reissue', [BackOfficePaymentLinkController::class, 'reissue'])->whereNumber('id')->name('reissue');
                    Route::delete('/{id}', [BackOfficePaymentLinkController::class, 'cancel'])->whereNumber('id')->name('destroy');
                });
                Route::prefix('finance/payment-links')->name('api.v1.backoffice.finance.payment-links.')->group(function () {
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
                    ->whereNumber('order')->name('api.v1.backoffice.orders.retry-stock-deduction');
                Route::post('orders/{order}/retry-stock', [RemoteOrderRecoveryController::class, 'retryStock'])
                    ->whereNumber('order')->name('api.v1.backoffice.orders.retry-stock');
                Route::post('orders/{order}/release-kds', [RemoteOrderRecoveryController::class, 'releaseKds'])
                    ->whereNumber('order')->name('api.v1.backoffice.orders.release-kds');

                // ==========================================
                // THERMAL PRINTING (PRD-SR-PRT-001)
                // ==========================================
                Route::prefix('printers')->name('api.v1.backoffice.printers.')->group(function () {
                    Route::get('/', [BackOfficePrinterController::class, 'index'])->name('index');
                    Route::post('/', [BackOfficePrinterController::class, 'store'])->middleware('role:admin')->name('store');
                    Route::get('/{id}', [BackOfficePrinterController::class, 'show'])->whereNumber('id')->name('show');
                    Route::put('/{id}', [BackOfficePrinterController::class, 'update'])->whereNumber('id')->middleware('role:admin')->name('update');
                    Route::delete('/{id}', [BackOfficePrinterController::class, 'destroy'])->whereNumber('id')->middleware('role:admin')->name('destroy');
                    Route::post('/{id}/test-print', [BackOfficePrinterController::class, 'testPrint'])->whereNumber('id')->middleware('role:admin')->name('test-print');
                });

                Route::prefix('print-station-routes')->name('api.v1.backoffice.print-station-routes.')->group(function () {
                    Route::get('/', [BackOfficeStationRouteController::class, 'index'])->name('index');
                    Route::post('/', [BackOfficeStationRouteController::class, 'store'])->middleware('role:admin')->name('store');
                    Route::put('/{id}', [BackOfficeStationRouteController::class, 'update'])->whereNumber('id')->middleware('role:admin')->name('update');
                    Route::delete('/{id}', [BackOfficeStationRouteController::class, 'destroy'])->whereNumber('id')->middleware('role:admin')->name('destroy');
                });

                Route::prefix('print-jobs')->name('api.v1.backoffice.print-jobs.')->group(function () {
                    Route::get('/', [BackOfficePrintJobController::class, 'index'])->name('index');
                    Route::get('/{id}', [BackOfficePrintJobController::class, 'show'])->whereNumber('id')->name('show');
                    Route::post('/{id}/reprint', [BackOfficePrintJobController::class, 'reprint'])->whereNumber('id')->middleware('role:admin')->name('reprint');
                    Route::post('/{id}/open-drawer', [BackOfficePrintJobController::class, 'openDrawer'])->whereNumber('id')->middleware('role:admin')->name('open-drawer');
                });

                // ==========================================
                // KDS STATION & ROUTING SETTINGS (PRD-SR-KDS-001)
                // ==========================================
                Route::prefix('kds')->name('api.v1.backoffice.kds.')->group(function () {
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
                Route::prefix('orders')->name('api.v1.backoffice.orders.')->group(function () {
                    Route::get('/', [BackOfficeOrderController::class, 'index'])->name('index');
                    Route::get('/{order}', [BackOfficeOrderController::class, 'show'])->whereNumber('order')->name('show');
                    Route::post('/{order}/void', [BackOfficeOrderController::class, 'void'])->whereNumber('order')->name('void');
                    Route::post('/{order}/refunds', [OrderRefundController::class, 'store'])->whereNumber('order')->name('refunds.store');
                });
            });

            Route::prefix('reports/inventory')
                ->name('api.v1.backoffice.reports.inventory.')
                ->middleware(['role:admin,manager,inventory'])
                ->group(function () {
                    Route::get('/summary', [InventoryReportController::class, 'summary'])->name('summary');
                    Route::get('/adjustments', [InventoryReportController::class, 'adjustments'])->name('adjustments');
                    Route::get('/waste', [InventoryReportController::class, 'waste'])->name('waste');
                    Route::get('/stock-card', [InventoryReportController::class, 'stockCard'])->name('stock-card');
                    Route::get('/variance', [InventoryReportController::class, 'variance'])->name('variance');
                    Route::get('/export', [InventoryReportController::class, 'export'])
                        ->middleware('throttle:report-export')
                        ->name('export');
                });

            Route::get('reports/inventory-overview', [ReportController::class, 'inventoryOverview'])
                ->name('api.v1.backoffice.reports.inventory-overview');

            /*
            |----------------------------------------------------------------------
            | INVENTORY MANAGEMENT AREA
            |----------------------------------------------------------------------
            | Accessible by Admin, Manager, and Inventory (Staf Gudang).
            */
            Route::prefix('inventory')->name('api.v1.backoffice.inventory.')->group(function () {

                // ==========================================
                // RAW MATERIAL CATEGORIES
                // ==========================================
                Route::apiResource('categories', RawMaterialCategoryController::class)
                    ->names('categories');

                // ==========================================
                // RAW MATERIAL MASTER
                // ==========================================
                // We exclude 'destroy' to enforce soft-deactivate via update logic.
                Route::apiResource('materials', RawMaterialController::class)
                    ->except(['destroy'])
                    ->names('materials');

                // Units usable for one material (dropdowns + factor preview).
                Route::get('materials/{id}/units', [RawMaterialController::class, 'units'])
                    ->name('materials.units');

                // Cost trail of one material (admin/manager only).
                Route::get('materials/{id}/cost-history', [RawMaterialController::class, 'costHistory'])
                    ->name('materials.cost-history');

                // Total valuation of the default outlet (admin/manager only).
                Route::get('valuation-summary', [RawMaterialController::class, 'valuationSummary'])
                    ->name('valuation-summary');

                // ==========================================
                // STOCK MOVEMENTS (AUDIT TRAIL)
                // ==========================================
                // Strictly locked to 'index' and 'store' for immutable audit trails.
                Route::post('movements/preview', [StockMovementController::class, 'preview'])
                    ->name('movements.preview');
                Route::post('movements/{id}/reverse', [StockMovementController::class, 'reverse'])
                    ->name('movements.reverse');
                Route::apiResource('movements', StockMovementController::class)
                    ->only(['index', 'store'])
                    ->names('movements');

                Route::prefix('refund-restocks')->name('refund-restocks.')->group(function () {
                    Route::get('/', [RefundRestockController::class, 'index'])->name('index');
                    Route::get('/{id}', [RefundRestockController::class, 'show'])->whereNumber('id')->name('show');
                    Route::post('/{id}/retry', [RefundRestockController::class, 'retry'])
                        ->whereNumber('id')
                        ->middleware('role:admin,manager')
                        ->name('retry');
                    Route::post('/{id}/dismiss', [RefundRestockController::class, 'dismiss'])
                        ->whereNumber('id')
                        ->middleware('role:admin,manager')
                        ->name('dismiss');
                });

                // Cost approvals: anomalous purchases submitted by inventory.
                Route::prefix('movement-requests')->name('movement-requests.')->group(function () {
                    Route::get('/', [StockMovementRequestController::class, 'index'])->name('index');
                    Route::post('/{id}/approve', [StockMovementRequestController::class, 'approve'])->name('approve');
                    Route::post('/{id}/reject', [StockMovementRequestController::class, 'reject'])->name('reject');
                });

                // ==========================================
                // UNITS & UNIT CONVERSIONS
                // ==========================================
                Route::apiResource('units', UnitController::class)->names('units');
                Route::apiResource('unit-conversions', UnitConversionController::class)->names('unit-conversions');

                // ==========================================
                // INVENTORY SETTINGS
                // ==========================================
                Route::get('settings', [InventorySettingController::class, 'show'])->name('settings.show');
                Route::put('settings', [InventorySettingController::class, 'update'])->name('settings.update');

                // ==========================================
                // STOCK OPNAME (PRD-SR-REP-002 v1.1)
                // ==========================================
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

                // ==========================================
                // STOCK TRANSFERS (PRD-SR-MOU-002)
                // ==========================================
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

            /*
            |----------------------------------------------------------------------
            | PURCHASING (PRD-SR-PUR-001 v1)
            |----------------------------------------------------------------------
            */
            Route::prefix('purchasing')->name('api.v1.backoffice.purchasing.')->group(function () {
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
                        Route::get('/export', [PurchaseOrderController::class, 'export'])->middleware('throttle:report-export')->name('export');
                        Route::get('/{id}', [PurchaseOrderController::class, 'show'])->whereNumber('id')->name('show');
                        Route::put('/{id}', [PurchaseOrderController::class, 'update'])->whereNumber('id')->name('update');
                        Route::post('/{id}/issue', [PurchaseOrderController::class, 'issue'])->whereNumber('id')->name('issue');
                        Route::post('/{id}/cancel', [PurchaseOrderController::class, 'cancel'])->whereNumber('id')->name('cancel');
                        Route::post('/{id}/short-close', [PurchaseOrderController::class, 'shortClose'])->whereNumber('id')->name('short-close');
                    });

                    Route::prefix('invoices')->name('invoices.')->group(function () {
                        Route::get('/', [SupplierInvoiceController::class, 'index'])->name('index');
                        Route::post('/', [SupplierInvoiceController::class, 'store'])->name('store');
                        Route::get('/export', [SupplierInvoiceController::class, 'export'])->middleware('throttle:report-export')->name('export');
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
                        Route::get('/export', [ApAgingController::class, 'export'])->middleware('throttle:report-export')->name('export');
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
            | OFFLINE SYNC REVIEW QUEUE & DEVICES (PRD-SR-OFF-001)
            |----------------------------------------------------------------------
            */
            Route::prefix('offline-sync')
                ->name('api.v1.backoffice.offline-sync.')
                ->middleware('role:admin,manager')
                ->group(function () {
                    Route::prefix('devices')->name('devices.')->group(function () {
                        Route::get('/', [BackOfficeOfflineSyncController::class, 'devices'])->name('index');
                        Route::post('/{id}/deactivate', [BackOfficeOfflineSyncController::class, 'deactivateDevice'])
                            ->whereNumber('id')
                            ->name('deactivate');
                    });

                    Route::prefix('issues')->name('issues.')->group(function () {
                        Route::get('/', [BackOfficeOfflineSyncController::class, 'issues'])
                            ->middleware('throttle:offline-review-badge')
                            ->name('index');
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
            | CATALOG MANAGEMENT AREA
            |----------------------------------------------------------------------
            | Admin/Manager manage the catalog; Inventory is read-only (policy).
            */
            Route::prefix('catalog')->name('api.v1.backoffice.catalog.')->group(function () {

                // ==========================================
                // CATALOG SETTINGS (food cost target)
                // ==========================================
                Route::get('settings', [CatalogSettingController::class, 'show'])->name('settings.show');
                Route::put('settings', [CatalogSettingController::class, 'update'])->name('settings.update');

                // ==========================================
                // RECIPE OVERVIEW (HPP and margin per variant)
                // ==========================================
                Route::get('recipes', [RecipeOverviewController::class, 'index'])->name('recipes.index');

                // ==========================================
                // MODIFIER SIMULATION (HPP, price and margin)
                // ==========================================
                // Admin/manager only (policy): inventory is denied because
                // the payload contains cost and margin figures.
                Route::post('modifier-simulations', [ModifierSimulationController::class, 'store'])
                    ->middleware('throttle:catalog-preview')
                    ->name('modifier-simulations.store');

                // ==========================================
                // MODIFIER GROUPS & OPTIONS
                // ==========================================
                // Inventory may read groups/options/rules; all writes are
                // admin/manager only through the policies.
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
                // Inventory is fully denied (locked rule); manager is
                // read-only here and the policies keep writes admin-only.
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

                        // ==========================================
                        // PER-CHANNEL ITEM PRICES & AVAILABILITY
                        // ==========================================
                        // Manager-maintained (locked rule), unlike the
                        // channel rates above which stay admin-only.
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
                                Route::post('/simulate', [ChannelBulkPricingController::class, 'simulate'])
                                    ->middleware('throttle:catalog-preview')
                                    ->name('simulate');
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
                        Route::post('/preview', [VariantRecipeController::class, 'preview'])
                            ->middleware('throttle:catalog-preview')
                            ->name('preview');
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
    Route::middleware(['auth:sanctum', 'active', 'throttle:api'])
        ->prefix('backoffice/reports/consolidated')
        ->name('api.v1.backoffice.reports.consolidated.')
        ->group(function () {
            Route::middleware('role:admin,manager')->group(function () {
                Route::get('/sales', [ConsolidatedReportController::class, 'sales'])->name('sales');
                Route::get('/sales/export', [ConsolidatedReportController::class, 'salesExport'])
                    ->middleware('throttle:report-export')
                    ->name('sales.export');
            });

            Route::middleware('role:admin,manager,inventory')->group(function () {
                Route::get('/inventory', [ConsolidatedReportController::class, 'inventory'])->name('inventory');
                Route::get('/inventory/export', [ConsolidatedReportController::class, 'inventoryExport'])
                    ->middleware('throttle:report-export')
                    ->name('inventory.export');
            });
        });

    /*
    |--------------------------------------------------------------------------
    | 3c. INTERNAL OPERATIONAL HEALTH (PRD-SR-OPS-001)
    |--------------------------------------------------------------------------
    | Platform-level, admin-only, and deliberately outside `outlet.context`:
    | monitoring must work without an outlet header or an active outlet.
    */
    Route::middleware(['auth:sanctum', 'active', 'role:admin', 'throttle:30,1'])
        ->prefix('backoffice/ops')
        ->name('api.v1.backoffice.ops.')
        ->group(function () {
            Route::get('/health', BackOfficeOpsHealthController::class)->name('health');
        });

    /*
    |--------------------------------------------------------------------------
    | 4. PROTECTED POS ROUTES
    |--------------------------------------------------------------------------
    | Main POS Gateway:
    | Accessible by Admin, Manager, and Cashier.
    | Inventory will be denied access to POS functionalities.
    */
    Route::middleware(['auth:sanctum', 'active', 'throttle:api', 'role:admin,manager,cashier'])
        ->prefix('pos')
        ->group(function () {

            // ==========================================
            // POS SECURITY & LOCK SCREEN
            // ==========================================
            Route::post('/auth/verify-pin', VerifyPinController::class)
                ->middleware('throttle:pin-verification')
                ->name('api.v1.pos.auth.verify-pin');

            // ==========================================
            // MASTER SHIFT (Read-Only untuk POS)
            // ==========================================
            Route::get('/master-shifts', [PosShiftController::class, 'active'])
                ->name('api.v1.pos.master-shifts.active');

            /*
            |----------------------------------------------------------------------
            | CASHIER SHIFT SESSION MODULE
            |----------------------------------------------------------------------
            | Handled by the cashier during their daily operations.
            */
            Route::prefix('shifts')->name('api.v1.pos.shifts.')->group(function () {

                Route::get('/current', [CashierShiftController::class, 'current'])
                    ->middleware('throttle:pos-catalog')
                    ->name('current');
                Route::get('/current/cash-movements', [CashierShiftController::class, 'cashMovements'])
                    ->middleware('throttle:pos-catalog')
                    ->name('cash-movements.index');
                Route::post('/current/cash-movements', [CashierShiftController::class, 'storeCashMovement'])
                    ->middleware('throttle:pin-verification')
                    ->name('cash-movements.store');
                Route::post('/current/cash-movements/{movement}/reverse', [CashierShiftController::class, 'reverseCashMovement'])
                    ->whereNumber('movement')
                    ->middleware('throttle:pin-verification')
                    ->name('cash-movements.reverse');
                Route::post('/current/x-report', [CashierShiftController::class, 'xReport'])
                    ->middleware('throttle:pin-verification')
                    ->name('x-report');

                Route::post('/start', [CashierShiftController::class, 'start'])->name('start');
                Route::post('/{id}/close', [CashierShiftController::class, 'close'])->whereNumber('id')->name('close');
                Route::post('/{id}/handover', [CashierShiftController::class, 'handover'])->whereNumber('id')->name('handover');

                // Post-close reports: deliberately outside any open-shift guard.
                Route::get('/{shift}/z-report', [CashierShiftController::class, 'zReport'])
                    ->whereNumber('shift')
                    ->middleware('throttle:pos-catalog')
                    ->name('z-report');
                Route::post('/{shift}/closing-note', [CashierShiftController::class, 'closingNote'])
                    ->whereNumber('shift')
                    ->name('closing-note');

            });

            // ==========================================
            // REMOTE PAYMENT LINKS (off-shift, PRD-SR-PAY-003 v1.1)
            // ==========================================
            Route::middleware(['outlet.context'])->prefix('payment-links')->name('api.v1.pos.payment-links.')->group(function () {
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
            Route::prefix('self-orders')->name('api.v1.pos.self-orders.')->middleware('pos.shift')->group(function () {
                Route::get('/', [PosSelfOrderController::class, 'index'])
                    ->middleware('throttle:pos-catalog')
                    ->name('index');
                Route::post('/{id}/confirm', [PosSelfOrderController::class, 'confirm'])
                    ->whereNumber('id')
                    ->name('confirm');
                Route::post('/{id}/reject', [PosSelfOrderController::class, 'reject'])
                    ->whereNumber('id')
                    ->name('reject');
            });

            // ==========================================
            // POS ORDERS (quote, checkout, shift history)
            // ==========================================
            // Outlet always comes from the open cashier shift. quote and the
            // GET endpoints use the pos-catalog bucket and are excluded from
            // the generic api limiter through routeIs in AppServiceProvider.
            Route::prefix('orders')->name('api.v1.pos.orders.')->group(function () {
                Route::post('/quote', [PosOrderController::class, 'quote'])
                    ->middleware(['pos.shift', 'throttle:pos-catalog'])
                    ->name('quote');
                Route::post('/', [PosOrderController::class, 'store'])
                    ->middleware('pos.shift')
                    ->name('store');
                Route::get('/', [PosOrderController::class, 'index'])
                    ->middleware(['pos.shift', 'throttle:pos-catalog'])
                    ->name('index');
                Route::get('/partially-paid', [PosOrderPaymentController::class, 'partiallyPaid'])
                    ->middleware(['pos.shift', 'throttle:pos-catalog'])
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
                    ->middleware(['pos.shift', 'throttle:pos-catalog'])
                    ->name('show');
            });

            // ==========================================
            // OFFLINE-FIRST OUTBOX (PRD-SR-OFF-001)
            // ==========================================
            // Register and bootstrap resolve the outlet from the open shift;
            // sync deliberately runs without pos.shift so a held outbox can be
            // uploaded after the shift was closed or force-closed.
            Route::post('/offline/devices/register', [PosOfflineController::class, 'registerDevice'])
                ->middleware('pos.shift')
                ->name('api.v1.pos.offline.devices.register');
            Route::get('/offline-bootstrap', [PosOfflineController::class, 'bootstrap'])
                ->middleware(['pos.shift', 'throttle:pos-catalog'])
                ->name('api.v1.pos.offline.bootstrap');
            Route::post('/sync/orders', [PosOfflineController::class, 'syncOrders'])
                ->name('api.v1.pos.sync.orders');

            // ==========================================
            // OPEN BILL / DINING
            // ==========================================
            Route::prefix('dining-areas')->name('api.v1.pos.dining-areas.')->group(function () {
                Route::get('/', [DiningController::class, 'areas'])
                    ->middleware(['pos.shift', 'throttle:pos-catalog'])
                    ->name('index');
            });

            Route::prefix('open-bills')->name('api.v1.pos.open-bills.')->middleware('pos.shift')->group(function () {
                Route::get('/', [DiningController::class, 'index'])->middleware('throttle:pos-catalog')->name('index');
                Route::post('/', [DiningController::class, 'store'])->name('store');
                Route::get('/{id}', [DiningController::class, 'show'])->whereNumber('id')->middleware('throttle:pos-catalog')->name('show');
                Route::post('/{id}/items', [DiningController::class, 'storeItem'])->whereNumber('id')->name('items.store');
                Route::put('/{id}/items/{item}', [DiningController::class, 'updateItem'])->whereNumber('id')->whereNumber('item')->name('items.update');
                Route::delete('/{id}/items/{item}', [DiningController::class, 'destroyItem'])->whereNumber('id')->whereNumber('item')->name('items.destroy');
                Route::post('/{id}/rounds/fire', [DiningController::class, 'fire'])
                    ->whereNumber('id')
                    ->middleware('throttle:pin-verification')
                    ->name('rounds.fire');
                Route::post('/{id}/items/{item}/void', [DiningController::class, 'voidItem'])
                    ->whereNumber('id')->whereNumber('item')
                    ->middleware('throttle:pin-verification')
                    ->name('items.void');
                Route::post('/{id}/move-table', [DiningController::class, 'moveTable'])->whereNumber('id')->name('move-table');
                Route::post('/{id}/merge', [DiningController::class, 'merge'])
                    ->whereNumber('id')
                    ->middleware('throttle:pin-verification')
                    ->name('merge');
                Route::post('/{id}/split', [DiningController::class, 'split'])
                    ->whereNumber('id')
                    ->middleware('throttle:pin-verification')
                    ->name('split');
                Route::post('/{id}/equal-split', [DiningController::class, 'equalSplit'])
                    ->whereNumber('id')
                    ->middleware('throttle:pin-verification')
                    ->name('equal-split');
                Route::post('/{id}/move-group', [DiningController::class, 'moveGroup'])
                    ->whereNumber('id')
                    ->name('move-group');
                Route::post('/{id}/print-proforma', [DiningController::class, 'printProforma'])
                    ->whereNumber('id')
                    ->middleware('throttle:pin-verification')
                    ->name('print-proforma');
                Route::post('/{id}/cancel', [DiningController::class, 'cancel'])
                    ->whereNumber('id')
                    ->middleware('throttle:pin-verification')
                    ->name('cancel');
                Route::post('/{id}/quote', [DiningController::class, 'quote'])->whereNumber('id')->middleware('throttle:pos-catalog')->name('quote');
                Route::post('/{id}/settle', [DiningController::class, 'settle'])->whereNumber('id')->name('settle');
            });

            // ==========================================
            // PAYMENT INTENTS (dynamic QRIS, PRD-SR-PAY-003)
            // ==========================================
            Route::prefix('payment-intents')->name('api.v1.pos.payment-intents.')->middleware('pos.shift')->group(function () {
                Route::post('/', [PaymentIntentController::class, 'store'])->name('store');
                Route::get('/{uuid}', [PaymentIntentController::class, 'show'])->name('show');
                Route::post('/{uuid}/refresh', [PaymentIntentController::class, 'refresh'])
                    ->middleware('throttle:pos-catalog')
                    ->name('refresh');
                Route::post('/{uuid}/cancel', [PaymentIntentController::class, 'cancel'])->name('cancel');
            });

            // ==========================================
            // POS CATALOG (channel-aware prices)
            // ==========================================
            Route::prefix('catalog')->name('catalog.')
                ->middleware(['pos.shift', 'throttle:pos-catalog'])
                ->group(function () {
                    Route::get('/channels', [PosCatalogController::class, 'channels'])->name('channels');
                    Route::get('/categories', [PosCatalogController::class, 'categories'])->name('categories');
                    Route::get('/', [PosCatalogController::class, 'index'])->name('index');
                });

            // ==========================================
            // THERMAL PRINTING (PRD-SR-PRT-001)
            // ==========================================
            Route::prefix('printing')->name('api.v1.pos.printing.')->middleware('pos.shift')->group(function () {
                Route::get('/config', [PosPrintingController::class, 'config'])->middleware('throttle:pos-catalog')->name('config');
                Route::post('/open-drawer', [PosPrintingController::class, 'openDrawer'])->middleware('throttle:pin-verification')->name('open-drawer');
            });

            Route::prefix('print-jobs')->name('api.v1.pos.print-jobs.')->group(function () {
                Route::post('/', [PosPrintingController::class, 'store'])->name('store');
                Route::post('/{id}/result', [PosPrintingController::class, 'result'])->whereNumber('id')->name('result');
                Route::post('/{id}/reprint', [PosPrintingController::class, 'reprint'])->whereNumber('id')->middleware('throttle:pin-verification')->name('reprint');
                Route::post('/{id}/open-drawer', [PosPrintingController::class, 'openDrawerForJob'])->whereNumber('id')->middleware('throttle:pin-verification')->name('open-drawer');
            });

            // ==========================================
            // ACTIVE CASHIERS (For Shift Handover Dropdown)
            // ==========================================
            Route::get('/active-cashiers', [UserController::class, 'getActiveCashiers'])
                ->name('api.v1.pos.active-cashiers');

        });

    /*
    |--------------------------------------------------------------------------
    | 4b. POS KDS DISPLAY ROUTES (PRD-SR-KDS-001)
    |--------------------------------------------------------------------------
    | Deliberately outside `pos.shift` so the kitchen role can display tickets
    | without a cashier shift. All GETs are read-only for cashier; mutations
    | are limited to admin/manager/kitchen.
    */
    Route::middleware(['auth:sanctum', 'active', 'throttle:api', 'role:admin,manager,kitchen,cashier', 'outlet.context'])
        ->prefix('pos/kds')
        ->name('api.v1.pos.kds.')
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
