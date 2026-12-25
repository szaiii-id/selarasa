<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Repositories\CashierShiftRepositoryInterface;
use App\Contracts\Repositories\ModifierGroupRepositoryInterface;
use App\Contracts\Repositories\ModifierOptionRepositoryInterface;
use App\Contracts\Repositories\ModifierSimulationRepositoryInterface;
use App\Contracts\Repositories\OrderRepositoryInterface;
use App\Contracts\Repositories\OutletCatalogSettingRepositoryInterface;
use App\Contracts\Repositories\OutletIngredientRepositoryInterface;
use App\Contracts\Repositories\OutletPaymentSettingRepositoryInterface;
use App\Contracts\Repositories\OutletReconciliationSettingRepositoryInterface;
use App\Contracts\Repositories\OutletRepositoryInterface;
use App\Contracts\Repositories\OutletSalesChannelRepositoryInterface;
use App\Contracts\Repositories\PaymentIntentRepositoryInterface;
use App\Contracts\Repositories\PaymentRefundRepositoryInterface;
use App\Contracts\Repositories\ProductCategoryRepositoryInterface;
use App\Contracts\Repositories\ProductModifierGroupRepositoryInterface;
use App\Contracts\Repositories\ProductRepositoryInterface;
use App\Contracts\Repositories\RawMaterialCategoryRepositoryInterface;
use App\Contracts\Repositories\RawMaterialRepositoryInterface;
use App\Contracts\Repositories\SalesChannelRepositoryInterface;
use App\Contracts\Repositories\ShiftRepositoryInterface;
use App\Contracts\Repositories\StockMovementRepositoryInterface;
use App\Contracts\Repositories\StockMovementRequestRepositoryInterface;
use App\Contracts\Repositories\UnitConversionRepositoryInterface;
use App\Contracts\Repositories\UnitRepositoryInterface;
use App\Contracts\Repositories\UserRepositoryInterface;
use App\Contracts\Repositories\VariantRecipeRepositoryInterface;
use App\Repositories\CashierShiftRepository;
use App\Repositories\ModifierGroupRepository;
use App\Repositories\ModifierOptionRepository;
use App\Repositories\ModifierSimulationRepository;
use App\Repositories\OrderRepository;
use App\Repositories\OutletCatalogSettingRepository;
use App\Repositories\OutletIngredientRepository;
use App\Repositories\OutletPaymentSettingRepository;
use App\Repositories\OutletReconciliationSettingRepository;
use App\Repositories\OutletRepository;
use App\Repositories\OutletSalesChannelRepository;
use App\Repositories\PaymentIntentRepository;
use App\Repositories\PaymentRefundRepository;
use App\Repositories\ProductCategoryRepository;
use App\Repositories\ProductModifierGroupRepository;
use App\Repositories\ProductRepository;
use App\Repositories\RawMaterialCategoryRepository;
use App\Repositories\RawMaterialRepository;
use App\Repositories\SalesChannelRepository;
use App\Repositories\ShiftRepository;
use App\Repositories\StockMovementRepository;
use App\Repositories\StockMovementRequestRepository;
use App\Repositories\UnitConversionRepository;
use App\Repositories\UnitRepository;
use App\Repositories\UserRepository;
use App\Repositories\VariantRecipeRepository;
use Illuminate\Support\ServiceProvider;

class RepositoryServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    public function register(): void
    {
        // User Repository
        $this->app->bind(
            UserRepositoryInterface::class,
            UserRepository::class
        );

        // Master Shift Repository
        $this->app->bind(
            ShiftRepositoryInterface::class,
            ShiftRepository::class
        );

        // Cashier Shift Session Repository
        $this->app->bind(
            CashierShiftRepositoryInterface::class,
            CashierShiftRepository::class
        );

        // ==========================================
        // INVENTORY MODULE REPOSITORIES
        // ==========================================
        $this->app->bind(
            RawMaterialCategoryRepositoryInterface::class,
            RawMaterialCategoryRepository::class
        );

        $this->app->bind(
            RawMaterialRepositoryInterface::class,
            RawMaterialRepository::class
        );

        $this->app->bind(
            StockMovementRepositoryInterface::class,
            StockMovementRepository::class
        );

        $this->app->bind(
            StockMovementRequestRepositoryInterface::class,
            StockMovementRequestRepository::class
        );

        $this->app->bind(
            UnitConversionRepositoryInterface::class,
            UnitConversionRepository::class
        );

        $this->app->bind(
            UnitRepositoryInterface::class,
            UnitRepository::class
        );

        // ==========================================
        // OUTLET / COSTING REPOSITORIES
        // ==========================================
        $this->app->bind(
            OutletRepositoryInterface::class,
            OutletRepository::class
        );

        $this->app->bind(
            OutletIngredientRepositoryInterface::class,
            OutletIngredientRepository::class
        );

        $this->app->bind(
            OutletCatalogSettingRepositoryInterface::class,
            OutletCatalogSettingRepository::class
        );

        // ==========================================
        // CATALOG MODULE REPOSITORIES
        // ==========================================
        $this->app->bind(
            ProductCategoryRepositoryInterface::class,
            ProductCategoryRepository::class
        );

        $this->app->bind(
            ProductRepositoryInterface::class,
            ProductRepository::class
        );

        $this->app->bind(
            VariantRecipeRepositoryInterface::class,
            VariantRecipeRepository::class
        );

        $this->app->bind(
            ModifierSimulationRepositoryInterface::class,
            ModifierSimulationRepository::class
        );

        $this->app->bind(
            ModifierGroupRepositoryInterface::class,
            ModifierGroupRepository::class
        );

        $this->app->bind(
            ModifierOptionRepositoryInterface::class,
            ModifierOptionRepository::class
        );

        $this->app->bind(
            ProductModifierGroupRepositoryInterface::class,
            ProductModifierGroupRepository::class
        );

        // ==========================================
        // SALES CHANNEL MODULE REPOSITORIES
        // ==========================================
        $this->app->bind(
            SalesChannelRepositoryInterface::class,
            SalesChannelRepository::class
        );

        $this->app->bind(
            OutletSalesChannelRepositoryInterface::class,
            OutletSalesChannelRepository::class
        );

        // ==========================================
        // ORDER MODULE REPOSITORIES
        // ==========================================
        $this->app->bind(
            OrderRepositoryInterface::class,
            OrderRepository::class
        );

        $this->app->bind(
            OutletReconciliationSettingRepositoryInterface::class,
            OutletReconciliationSettingRepository::class
        );

        $this->app->bind(
            OutletPaymentSettingRepositoryInterface::class,
            OutletPaymentSettingRepository::class
        );

        // ==========================================
        // PAYMENT GATEWAY MODULE REPOSITORIES
        // ==========================================
        $this->app->bind(
            PaymentIntentRepositoryInterface::class,
            PaymentIntentRepository::class
        );

        $this->app->bind(
            PaymentRefundRepositoryInterface::class,
            PaymentRefundRepository::class
        );
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        //
    }
}
