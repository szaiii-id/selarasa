<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useAuthStore } from '@/shared/stores/authStore';
import { useLowStockAlert } from '@/shared/composables/useLowStockAlert';
import SidebarNavLink from './SidebarNavLink.vue';
import SidebarInventorySection from './SidebarInventorySection.vue';
import SidebarPurchasingSection from './SidebarPurchasingSection.vue';

withDefaults(
  defineProps<{
    /** Jumlah pengajuan biaya yang menunggu review. */
    pendingApprovalCount?: number;
    /** Hanya admin/manager yang melihat tautan Persetujuan Biaya. */
    canReviewCostApprovals?: boolean;
    /** Jumlah issue offline open needs_review untuk badge. */
    openOfflineReviewCount?: number;
  }>(),
  { pendingApprovalCount: 0, canReviewCostApprovals: false, openOfflineReviewCount: 0 },
);

const authStore = useAuthStore();
const route = useRoute();

// ==========================================
// ROLE HELPERS
// ==========================================
const canManageUsers = computed(
  () => authStore.user?.role === 'admin' || authStore.user?.role === 'manager'
);

const canManageShifts = computed(
  () => authStore.user?.role === 'admin' || authStore.user?.role === 'manager'
);

// Order monitoring is admin/manager only; inventory never sees it.
const canManageOrders = computed(
  () => authStore.user?.role === 'admin' || authStore.user?.role === 'manager'
);

// Laporan inventory adalah laporan operasional (bukan finansial): ketiga
// role gudang boleh membukanya.
const canAccessInventoryReports = computed(() =>
  ['admin', 'manager', 'inventory'].includes(authStore.user?.role || '')
);

const canAccessInventory = computed(() =>
  ['admin', 'manager', 'inventory'].includes(authStore.user?.role || '')
);

const canAccessCatalog = computed(() =>
  ['admin', 'manager', 'inventory'].includes(authStore.user?.role || '')
);

const canAccessPurchasing = computed(() =>
  ['admin', 'manager', 'inventory'].includes(authStore.user?.role || '')
);

const canManagePurchasing = computed(
  () => authStore.user?.role === 'admin' || authStore.user?.role === 'manager'
);

// Sales channels are money data: inventory is denied by the backend too.
const canManageChannels = computed(
  () => authStore.user?.role === 'admin' || authStore.user?.role === 'manager'
);

// Outlet operational settings are admin/manager; inventory has no tab access.
const canManageOutletSettings = computed(
  () => authStore.user?.role === 'admin' || authStore.user?.role === 'manager'
);

// Offline sync review queue is admin/manager only.
const canManageOfflineSync = computed(
  () => authStore.user?.role === 'admin' || authStore.user?.role === 'manager'
);

// ==========================================
// INVENTORY SECTION STATE
// ==========================================
const inventoryOpen = ref(route.path.startsWith('/inventory'));
const purchasingOpen = ref(route.path.startsWith('/purchasing'));

watch(
  () => route.path,
  (path) => {
    if (path.startsWith('/inventory')) {
      inventoryOpen.value = true;
    }
    if (path.startsWith('/purchasing')) {
      purchasingOpen.value = true;
    }
  },
);

// ==========================================
// LOW STOCK BADGE
// ==========================================
const { count: lowStockCount } = useLowStockAlert();
</script>

<template>
  <nav class="flex-1 p-4 space-y-2 overflow-y-auto">

    <!-- ========================================== -->
    <!-- DASHBOARD                                  -->
    <!-- ========================================== -->
    <SidebarNavLink to="/dashboard" label="Dashboard">
      <template #icon="{ isActive }">
        <svg
          class="w-5 h-5 shrink-0 transition-colors"
          :class="isActive ? 'text-surface' : 'text-text-secondary'"
          viewBox="0 0 24 24"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          stroke-linecap="round"
          stroke-linejoin="round"
        >
          <rect x="3" y="3" width="7" height="7"></rect>
          <rect x="14" y="3" width="7" height="7"></rect>
          <rect x="14" y="14" width="7" height="7"></rect>
          <rect x="3" y="14" width="7" height="7"></rect>
        </svg>
      </template>
    </SidebarNavLink>

    <!-- ========================================== -->
    <!-- USER MANAGEMENT                            -->
    <!-- ========================================== -->
    <SidebarNavLink v-if="authStore.user?.role === 'admin'" to="/outlets" label="Outlet Management">
      <template #icon="{ isActive }">
        <svg class="w-5 h-5 shrink-0 transition-colors" :class="isActive ? 'text-surface' : 'text-text-secondary'" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M3 21h18M5 21V7l7-4 7 4v14M9 21v-6h6v6" />
        </svg>
      </template>
    </SidebarNavLink>

    <SidebarNavLink v-if="canManageUsers" to="/users" label="User Management">
      <template #icon="{ isActive }">
        <svg
          class="w-5 h-5 shrink-0 transition-colors"
          :class="isActive ? 'text-surface' : 'text-text-secondary'"
          viewBox="0 0 24 24"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          stroke-linecap="round"
          stroke-linejoin="round"
        >
          <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
          <circle cx="9" cy="7" r="4"></circle>
          <path d="M23 21v-2a4 4 0 0 0-3-3.87"></path>
          <path d="M16 3.13a4 4 0 0 1 0 7.75"></path>
        </svg>
      </template>
    </SidebarNavLink>

    <!-- ========================================== -->
    <!-- SHIFT MANAGEMENT                           -->
    <!-- ========================================== -->
    <SidebarNavLink v-if="canManageShifts" to="/shifts" label="Shift Management">
      <template #icon="{ isActive }">
        <svg
          class="w-5 h-5 shrink-0 transition-colors"
          :class="isActive ? 'text-surface' : 'text-text-secondary'"
          fill="none"
          viewBox="0 0 24 24"
          stroke="currentColor"
          stroke-width="2"
        >
          <path
            stroke-linecap="round"
            stroke-linejoin="round"
            d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"
          />
        </svg>
      </template>
    </SidebarNavLink>

    <!-- ========================================== -->
    <!-- ORDER MONITORING                           -->
    <!-- ========================================== -->
    <SidebarNavLink v-if="canManageOrders" to="/orders" label="Orders">
      <template #icon="{ isActive }">
        <svg
          class="w-5 h-5 shrink-0 transition-colors"
          :class="isActive ? 'text-surface' : 'text-text-secondary'"
          fill="none"
          viewBox="0 0 24 24"
          stroke="currentColor"
          stroke-width="2"
          stroke-linecap="round"
          stroke-linejoin="round"
        >
          <path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2" />
          <rect x="9" y="3" width="6" height="4" rx="1" />
          <path d="M9 12h6M9 16h6" />
        </svg>
      </template>
    </SidebarNavLink>

    <!-- ========================================== -->
    <!-- PAYMENT GATEWAY                            -->
    <!-- ========================================== -->
    <SidebarNavLink v-if="canManageOrders" to="/payments" label="Pembayaran">
      <template #icon="{ isActive }">
        <svg
          class="w-5 h-5 shrink-0 transition-colors"
          :class="isActive ? 'text-surface' : 'text-text-secondary'"
          viewBox="0 0 24 24"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          stroke-linecap="round"
          stroke-linejoin="round"
        >
          <rect x="2" y="5" width="20" height="14" rx="2" />
          <path d="M2 10h20M6 15h4" />
        </svg>
      </template>
    </SidebarNavLink>

    <SidebarNavLink v-if="canManageOrders" to="/finance/payment-links" label="Link Pembayaran">
      <template #icon="{ isActive }">
        <svg
          class="w-5 h-5 shrink-0 transition-colors"
          :class="isActive ? 'text-surface' : 'text-text-secondary'"
          viewBox="0 0 24 24"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          stroke-linecap="round"
          stroke-linejoin="round"
        >
          <path d="M10 13a5 5 0 007.07 0l2.12-2.12a5 5 0 00-7.07-7.07L11 4.93" />
          <path d="M14 11a5 5 0 00-7.07 0L4.81 13.12a5 5 0 007.07 7.07L13 19.07" />
        </svg>
      </template>
    </SidebarNavLink>

    <!-- ========================================== -->
    <!-- REPORTS                                    -->
    <!-- ========================================== -->
    <SidebarNavLink v-if="canManageOrders" to="/reports" label="Laporan">
      <template #icon="{ isActive }">
        <svg
          class="w-5 h-5 shrink-0 transition-colors"
          :class="isActive ? 'text-surface' : 'text-text-secondary'"
          fill="none"
          viewBox="0 0 24 24"
          stroke="currentColor"
          stroke-width="2"
          stroke-linecap="round"
          stroke-linejoin="round"
        >
          <path d="M3 3v18h18" />
          <path d="M7 14l4-4 3 3 5-6" />
        </svg>
      </template>
    </SidebarNavLink>

    <!-- Laporan Inventory (operasional, admin/manager/inventory) -->
    <SidebarNavLink
      v-if="canAccessInventoryReports"
      to="/reports/inventory"
      label="Laporan Inventory"
    >
      <template #icon="{ isActive }">
        <svg
          class="w-5 h-5 shrink-0 transition-colors"
          :class="isActive ? 'text-surface' : 'text-text-secondary'"
          fill="none"
          viewBox="0 0 24 24"
          stroke="currentColor"
          stroke-width="2"
          stroke-linecap="round"
          stroke-linejoin="round"
        >
          <path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2" />
          <rect x="9" y="3" width="6" height="4" rx="1" />
          <path d="M8 12h8M8 16h5" />
        </svg>
      </template>
    </SidebarNavLink>

    <!-- Laporan Konsolidasi lintas outlet (timezone-aware) -->
    <SidebarNavLink
      v-if="canAccessInventoryReports"
      to="/reports/consolidated"
      label="Laporan Konsolidasi"
    >
      <template #icon="{ isActive }">
        <svg
          class="w-5 h-5 shrink-0 transition-colors"
          :class="isActive ? 'text-surface' : 'text-text-secondary'"
          viewBox="0 0 24 24"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          stroke-linecap="round"
          stroke-linejoin="round"
        >
          <path d="M4 20V10M10 20V4M16 20v-7M22 20H2" />
        </svg>
      </template>
    </SidebarNavLink>

    <!-- ========================================== -->
    <!-- DINING & OPEN BILL                         -->
    <!-- ========================================== -->
    <SidebarNavLink v-if="canManageOrders" to="/dining" label="Meja & Open Bill">
      <template #icon="{ isActive }">
        <svg
          class="w-5 h-5 shrink-0 transition-colors"
          :class="isActive ? 'text-surface' : 'text-text-secondary'"
          fill="none"
          viewBox="0 0 24 24"
          stroke="currentColor"
          stroke-width="2"
          stroke-linecap="round"
          stroke-linejoin="round"
        >
          <path d="M3 10h18M5 10V6a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2v4M5 10v8m14-8v8M3 18h18" />
        </svg>
      </template>
    </SidebarNavLink>

    <SidebarNavLink v-if="canManageOrders" to="/self-order" label="Self Order QR">
      <template #icon="{ isActive }">
        <svg
          class="w-5 h-5 shrink-0 transition-colors"
          :class="isActive ? 'text-surface' : 'text-text-secondary'"
          viewBox="0 0 24 24"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          stroke-linecap="round"
          stroke-linejoin="round"
        >
          <rect x="3" y="3" width="7" height="7" rx="1" />
          <rect x="14" y="3" width="7" height="7" rx="1" />
          <rect x="3" y="14" width="7" height="7" rx="1" />
          <path d="M14 14h3v3h-3zM20 14v3M14 20h6" />
        </svg>
      </template>
    </SidebarNavLink>

    <!-- ========================================== -->
    <!-- OPERASIONAL (admin/manager)                -->
    <!-- ========================================== -->
    <template v-if="canManageOfflineSync">
      <p class="px-4 pt-3 pb-1 text-[10px] font-bold uppercase tracking-[0.18em] text-text-secondary">
        Operasional
      </p>
      <SidebarNavLink
        to="/operations/offline-sync"
        label="Antrean Review Sync"
        :badge="openOfflineReviewCount"
      >
        <template #icon="{ isActive }">
          <svg
            class="w-5 h-5 shrink-0 transition-colors"
            :class="isActive ? 'text-surface' : 'text-text-secondary'"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="2"
            stroke-linecap="round"
            stroke-linejoin="round"
          >
            <path d="M21 12a9 9 0 01-15.5 6.36L3 16" />
            <path d="M3 21v-5h5" />
            <path d="M3 12a9 9 0 0115.5-6.36L21 8" />
            <path d="M21 3v5h-5" />
          </svg>
        </template>
      </SidebarNavLink>
    </template>

    <!-- ========================================== -->
    <!-- PURCHASING GROUP (collapsible)             -->
    <!-- ========================================== -->
    <SidebarPurchasingSection
      v-if="canAccessPurchasing"
      v-model:open="purchasingOpen"
      :can-manage="canManagePurchasing"
    />

    <!-- ========================================== -->
    <!-- INVENTORY GROUP (collapsible)              -->
    <!-- ========================================== -->
    <SidebarInventorySection
      v-if="canAccessInventory"
      v-model:open="inventoryOpen"
      :low-stock-count="lowStockCount"
      :pending-approval-count="pendingApprovalCount"
      :can-review-cost-approvals="canReviewCostApprovals"
    />

    <!-- ========================================== -->
    <!-- PENGATURAN OUTLET                          -->
    <!-- ========================================== -->
    <SidebarNavLink
      v-if="canManageOutletSettings"
      to="/settings/outlet"
      label="Pengaturan Outlet"
    >
      <template #icon="{ isActive }">
        <svg
          class="w-5 h-5 shrink-0 transition-colors"
          :class="isActive ? 'text-surface' : 'text-text-secondary'"
          viewBox="0 0 24 24"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          stroke-linecap="round"
          stroke-linejoin="round"
        >
          <circle cx="12" cy="12" r="3" />
          <path d="M19.4 15a1.65 1.65 0 00.33 1.82l.06.06a2 2 0 01-2.83 2.83l-.06-.06a1.65 1.65 0 00-1.82-.33 1.65 1.65 0 00-1 1.51V21a2 2 0 01-4 0v-.09a1.65 1.65 0 00-1-1.51 1.65 1.65 0 00-1.82.33l-.06.06a2 2 0 01-2.83-2.83l.06-.06A1.65 1.65 0 004.6 15a1.65 1.65 0 00-1.51-1H3a2 2 0 010-4h.09a1.65 1.65 0 001.51-1 1.65 1.65 0 00-.33-1.82l-.06-.06a2 2 0 012.83-2.83l.06.06A1.65 1.65 0 009 4.6a1.65 1.65 0 001-1.51V3a2 2 0 014 0v.09a1.65 1.65 0 001 1.51 1.65 1.65 0 001.82-.33l.06-.06a2 2 0 012.83 2.83l-.06.06A1.65 1.65 0 0019.4 9a1.65 1.65 0 001.51 1H21a2 2 0 010 4h-.09a1.65 1.65 0 00-1.51 1z" />
        </svg>
      </template>
    </SidebarNavLink>

    <SidebarNavLink
      v-if="canManageOutletSettings"
      to="/settings/printers"
      label="Printer"
    >
      <template #icon="{ isActive }">
        <svg
          class="w-5 h-5 shrink-0 transition-colors"
          :class="isActive ? 'text-surface' : 'text-text-secondary'"
          viewBox="0 0 24 24"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          stroke-linecap="round"
          stroke-linejoin="round"
        >
          <path d="M6 9V3h12v6M6 18H4a2 2 0 01-2-2v-5a2 2 0 012-2h16a2 2 0 012 2v5a2 2 0 01-2 2h-2" />
          <rect x="6" y="14" width="12" height="8" rx="1" />
        </svg>
      </template>
    </SidebarNavLink>

    <SidebarNavLink
      v-if="canManageOutletSettings"
      to="/settings/kds"
      label="KDS"
    >
      <template #icon="{ isActive }">
        <svg
          class="w-5 h-5 shrink-0 transition-colors"
          :class="isActive ? 'text-surface' : 'text-text-secondary'"
          viewBox="0 0 24 24"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          stroke-linecap="round"
          stroke-linejoin="round"
        >
          <rect x="3" y="4" width="18" height="14" rx="2" />
          <path d="M8 21h8M12 18v3M7 9h3M7 13h6" />
        </svg>
      </template>
    </SidebarNavLink>

    <!-- ========================================== -->
    <!-- MENU CATALOG                               -->
    <!-- ========================================== -->
    <SidebarNavLink
      v-if="canAccessCatalog"
      to="/catalog/categories"
      label="Menu Categories"
    >
      <template #icon="{ isActive }">
        <svg
          class="w-5 h-5 shrink-0 transition-colors"
          :class="isActive ? 'text-surface' : 'text-text-secondary'"
          viewBox="0 0 24 24"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          stroke-linecap="round"
          stroke-linejoin="round"
        >
          <path d="M7 7h.01M7 3h5a2 2 0 012 2v14a2 2 0 01-2 2H7a2 2 0 01-2-2V5a2 2 0 012-2zm10 4l-3 3 3 3" />
        </svg>
      </template>
    </SidebarNavLink>

    <SidebarNavLink
      v-if="canAccessCatalog"
      to="/catalog/products"
      label="Menu Products"
    >
      <template #icon="{ isActive }">
        <svg
          class="w-5 h-5 shrink-0 transition-colors"
          :class="isActive ? 'text-surface' : 'text-text-secondary'"
          viewBox="0 0 24 24"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          stroke-linecap="round"
          stroke-linejoin="round"
        >
          <path d="M4 6h16M4 12h16M4 18h10" />
          <circle cx="19" cy="18" r="2" />
        </svg>
      </template>
    </SidebarNavLink>

    <SidebarNavLink
      v-if="canAccessCatalog"
      to="/catalog/recipes"
      label="Resep & HPP"
    >
      <template #icon="{ isActive }">
        <svg
          class="w-5 h-5 shrink-0 transition-colors"
          :class="isActive ? 'text-surface' : 'text-text-secondary'"
          viewBox="0 0 24 24"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          stroke-linecap="round"
          stroke-linejoin="round"
        >
          <path d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253" />
        </svg>
      </template>
    </SidebarNavLink>

    <SidebarNavLink
      v-if="canManageChannels"
      to="/catalog/sales-channels"
      label="Sales Channels"
    >
      <template #icon="{ isActive }">
        <svg
          class="w-5 h-5 shrink-0 transition-colors"
          :class="isActive ? 'text-surface' : 'text-text-secondary'"
          viewBox="0 0 24 24"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          stroke-linecap="round"
          stroke-linejoin="round"
        >
          <path d="M3 9l1.5-5h15L21 9M4 9v11h16V9M9 20v-6h6v6" />
        </svg>
      </template>
    </SidebarNavLink>

    <SidebarNavLink
      v-if="canAccessCatalog"
      to="/catalog/modifiers"
      label="Modifiers"
    >
      <template #icon="{ isActive }">
        <svg
          class="w-5 h-5 shrink-0 transition-colors"
          :class="isActive ? 'text-surface' : 'text-text-secondary'"
          viewBox="0 0 24 24"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          stroke-linecap="round"
          stroke-linejoin="round"
        >
          <path d="M4 6h10M18 6h2M4 12h2M10 12h10M4 18h10M18 18h2" />
          <circle cx="16" cy="6" r="2" />
          <circle cx="8" cy="12" r="2" />
          <circle cx="16" cy="18" r="2" />
        </svg>
      </template>
    </SidebarNavLink>

  </nav>
</template>
