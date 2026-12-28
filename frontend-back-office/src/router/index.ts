import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router';
import AuthLayout from '@shared/layouts/AuthLayout.vue';
import Login from '../pages/Login.vue';
import { useAuthStore } from '@/shared/stores/authStore';

declare module 'vue-router' {
  interface RouteMeta {
    layout?: typeof AuthLayout;
    requiresAuth?: boolean;
    allowedRoles?: ('admin' | 'manager' | 'inventory' | 'cashier' | 'kitchen')[];
  }
}

const routes: RouteRecordRaw[] = [
  {
    path: '/login',
    name: 'Login',
    component: Login,
    meta: { layout: AuthLayout }
  },

  // ==========================================
  // BACKOFFICE (nested layout)
  // ==========================================
  {
    path: '/',
    component: () => import('../layouts/BackofficeLayout.vue'),
    meta: { requiresAuth: true },
    children: [
      {
        path: 'dashboard',
        name: 'Dashboard',
        component: () => import('../pages/Dashboard.vue'),
      },
      {
        path: 'outlets',
        name: 'OutletManagement',
        component: () => import('../pages/outlets/OutletsPage.vue'),
        meta: { allowedRoles: ['admin'] }
      },
      {
        path: 'settings/outlet',
        name: 'OutletSettings',
        component: () => import('../pages/settings/OutletSettingsPage.vue'),
        meta: { allowedRoles: ['admin', 'manager'] }
      },
      {
        path: 'settings/printers',
        name: 'PrintersSettings',
        component: () => import('../pages/settings/PrintersSettingsPage.vue'),
        meta: { allowedRoles: ['admin', 'manager'] }
      },
      {
        path: 'settings/kds',
        name: 'KdsSettings',
        component: () => import('../pages/settings/KdsSettingsPage.vue'),
        meta: { allowedRoles: ['admin', 'manager'] }
      },
      {
        path: 'users',
        name: 'UserManagement',
        component: () => import('../pages/users/UserIndex.vue'),
        meta: { allowedRoles: ['admin', 'manager'] }
      },
      {
        path: 'shifts',
        name: 'ShiftManagement',
        component: () => import('../pages/shift/ShiftManagementPage.vue'),
        meta: { allowedRoles: ['admin', 'manager'] }
      },
      {
        path: 'orders',
        name: 'OrderMonitoring',
        component: () => import('../pages/orders/OrderIndex.vue'),
        meta: { allowedRoles: ['admin', 'manager'] }
      },
      {
        path: 'payments',
        name: 'Payments',
        component: () => import('../pages/payments/PaymentOpsIndex.vue'),
        meta: { allowedRoles: ['admin', 'manager'] }
      },
      {
        path: 'finance/payment-links',
        name: 'PaymentLinks',
        component: () => import('../pages/finance/PaymentLinksPage.vue'),
        meta: { allowedRoles: ['admin', 'manager'] }
      },
      {
        path: 'operations/offline-sync',
        name: 'OfflineSyncReview',
        component: () => import('../pages/operations/OfflineSyncIndex.vue'),
        meta: { allowedRoles: ['admin', 'manager'] }
      },
      {
        path: 'reports',
        name: 'Reports',
        component: () => import('../pages/reports/ReportIndex.vue'),
        meta: { allowedRoles: ['admin', 'manager'] }
      },
      {
        path: 'reports/inventory',
        name: 'InventoryReports',
        component: () => import('../pages/reports/InventoryReportIndex.vue'),
        meta: { allowedRoles: ['admin', 'manager', 'inventory'] }
      },
      {
        path: 'reports/consolidated',
        name: 'ConsolidatedReports',
        component: () => import('../pages/reports/ConsolidatedReportIndex.vue'),
        meta: { allowedRoles: ['admin', 'manager', 'inventory'] }
      },
      {
        path: 'dining',
        name: 'Dining',
        component: () => import('../pages/dining/DiningIndex.vue'),
        meta: { allowedRoles: ['admin', 'manager'] }
      },
      {
        path: 'self-order',
        name: 'SelfOrder',
        component: () => import('../pages/self-order/SelfOrderPage.vue'),
        meta: { allowedRoles: ['admin', 'manager'] }
      },
      {
        path: 'inventory/opnames',
        name: 'InventoryStockOpnames',
        component: () => import('../pages/inventory/StockOpnameIndex.vue'),
        meta: { allowedRoles: ['admin', 'manager', 'inventory'] }
      },
      {
        path: 'inventory/opnames/:id',
        name: 'InventoryStockOpnameDetail',
        component: () => import('../pages/inventory/StockOpnameDetail.vue'),
        meta: { allowedRoles: ['admin', 'manager', 'inventory'] }
      },
      {
        path: 'inventory/transfers',
        name: 'InventoryTransfers',
        component: () => import('../pages/inventory/TransferIndex.vue'),
        meta: { allowedRoles: ['admin', 'manager', 'inventory'] }
      },
      {
        path: 'inventory/transfers/:id',
        name: 'InventoryTransferDetail',
        component: () => import('../pages/inventory/TransferDetail.vue'),
        meta: { allowedRoles: ['admin', 'manager', 'inventory'] }
      },
      {
        path: 'inventory/categories',
        name: 'InventoryCategories',
        component: () => import('../pages/inventory/CategoryIndex.vue'),
        meta: { allowedRoles: ['admin', 'manager', 'inventory'] }
      },
      {
        path: 'inventory/materials',
        name: 'InventoryMaterials',
        component: () => import('../pages/inventory/MaterialIndex.vue'),
        meta: { allowedRoles: ['admin', 'manager', 'inventory'] }
      },
      {
        path: 'inventory/stock-movements',
        name: 'InventoryStockMovements',
        component: () => import('../pages/inventory/MovementIndex.vue'),
        meta: { allowedRoles: ['admin', 'manager', 'inventory'] }
      },
      {
        path: 'inventory/refund-restocks',
        name: 'InventoryRefundRestocks',
        component: () => import('../pages/inventory/RefundRestockIndex.vue'),
        meta: { allowedRoles: ['admin', 'manager', 'inventory'] }
      },
      {
        path: 'inventory/cost-approvals',
        name: 'InventoryCostApprovals',
        component: () => import('../pages/inventory/CostApprovalIndex.vue'),
        meta: { allowedRoles: ['admin', 'manager'] }
      },
      {
        path: 'inventory/units',
        name: 'InventoryUnits',
        component: () => import('../pages/inventory/UnitIndex.vue'),
        meta: { allowedRoles: ['admin', 'manager', 'inventory'] }
      },
      {
        path: 'catalog/categories',
        name: 'CatalogCategories',
        component: () => import('../pages/catalog/CategoryIndex.vue'),
        meta: { allowedRoles: ['admin', 'manager', 'inventory'] }
      },
      {
        path: 'catalog/products',
        name: 'CatalogProducts',
        component: () => import('../pages/catalog/ProductIndex.vue'),
        meta: { allowedRoles: ['admin', 'manager', 'inventory'] }
      },
      {
        path: 'catalog/recipes',
        name: 'CatalogRecipes',
        component: () => import('../pages/catalog/RecipeIndex.vue'),
        meta: { allowedRoles: ['admin', 'manager', 'inventory'] }
      },
      {
        path: 'catalog/modifiers',
        name: 'ModifierIndex',
        component: () => import('../pages/catalog/ModifierIndex.vue'),
        meta: { allowedRoles: ['admin', 'manager', 'inventory'] }
      },
      {
        path: 'catalog/modifiers/:groupId',
        name: 'ModifierDetail',
        component: () => import('../pages/catalog/ModifierDetail.vue'),
        meta: { allowedRoles: ['admin', 'manager', 'inventory'] }
      },
      {
        path: 'catalog/sales-channels',
        name: 'SalesChannelIndex',
        component: () => import('../pages/catalog/SalesChannelIndex.vue'),
        meta: { allowedRoles: ['admin', 'manager'] }
      },
      {
        path: 'catalog/sales-channels/:channelId/prices',
        name: 'ChannelPriceMatrix',
        component: () => import('../pages/catalog/ChannelPriceMatrix.vue'),
        meta: { allowedRoles: ['admin', 'manager'] }
      },
      {
        path: 'catalog/variants/:variantId/recipe',
        name: 'VariantRecipe',
        component: () => import('../pages/catalog/VariantRecipe.vue'),
        meta: { allowedRoles: ['admin', 'manager', 'inventory'] }
      },
      {
        path: 'purchasing/suppliers',
        name: 'PurchasingSuppliers',
        component: () => import('../pages/purchasing/SupplierIndex.vue'),
        meta: { allowedRoles: ['admin', 'manager', 'inventory'] }
      },
      {
        path: 'purchasing/purchase-orders',
        name: 'PurchasingPurchaseOrders',
        component: () => import('../pages/purchasing/PurchaseOrderIndex.vue'),
        meta: { allowedRoles: ['admin', 'manager'] }
      },
      {
        path: 'purchasing/goods-receipts',
        name: 'PurchasingGoodsReceipts',
        component: () => import('../pages/purchasing/GoodsReceiptIndex.vue'),
        meta: { allowedRoles: ['admin', 'manager', 'inventory'] }
      },
      {
        path: 'purchasing/goods-receipts/:id',
        name: 'PurchasingGoodsReceiptDetail',
        component: () => import('../pages/purchasing/GoodsReceiptDetail.vue'),
        meta: { allowedRoles: ['admin', 'manager', 'inventory'] }
      },
      {
        path: 'purchasing/invoices',
        name: 'PurchasingInvoices',
        component: () => import('../pages/purchasing/InvoiceIndex.vue'),
        meta: { allowedRoles: ['admin', 'manager'] }
      },
      {
        path: 'purchasing/invoices/:id',
        name: 'PurchasingInvoiceDetail',
        component: () => import('../pages/purchasing/InvoiceDetail.vue'),
        meta: { allowedRoles: ['admin', 'manager'] }
      },
      {
        path: 'purchasing/payments',
        name: 'PurchasingPayments',
        component: () => import('../pages/purchasing/PaymentIndex.vue'),
        meta: { allowedRoles: ['admin', 'manager'] }
      },
      {
        path: 'purchasing/ap-aging',
        name: 'PurchasingApAging',
        component: () => import('../pages/purchasing/ApAgingIndex.vue'),
        meta: { allowedRoles: ['admin', 'manager'] }
      },
    ]
  },

  {
    path: '/:pathMatch(.*)*',
    redirect: '/login'
  }
];

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  routes,
});

router.beforeEach(async (to) => {
  const authStore = useAuthStore();
  
  if (!authStore.isSessionChecked && to.name !== 'Login') {
    await authStore.fetchUser();
  }

  const isAuthenticated = authStore.isAuthenticated;

  if (to.meta.requiresAuth && !isAuthenticated) {
    return { name: 'Login' };
  }

  if (to.name === 'Login' && isAuthenticated) {
    return { name: 'Dashboard' };
  }

  if (to.meta.allowedRoles) {
    const userRole = authStore.user?.role;
    
    if (userRole && !to.meta.allowedRoles.includes(userRole)) {
      return { name: 'Dashboard' }; 
    }
  }

  return true;
});

export default router;