<script setup lang="ts">
import { computed } from 'vue';
import { useRoute } from 'vue-router';

const props = withDefaults(
  defineProps<{
    lowStockCount: number;
    pendingApprovalCount?: number;
    canReviewCostApprovals?: boolean;
    open: boolean;
  }>(),
  { pendingApprovalCount: 0, canReviewCostApprovals: false },
);

const emit = defineEmits<{
  (e: 'update:open', value: boolean): void;
}>();

const route = useRoute();

const isInventoryActive = computed(
  () =>
    route.path.startsWith('/inventory') ||
    route.path.startsWith('/reports/inventory') ||
    route.path.startsWith('/catalog/recipes'),
);

const isOpnamesActive = computed(() => route.path.startsWith('/inventory/opnames'));
const isTransfersActive = computed(() => route.path.startsWith('/inventory/transfers'));

const toggleInventory = () => {
  emit('update:open', !props.open);
};
</script>

<template>
  <div class="space-y-1">

    <!-- Group Header Button -->
    <button
      type="button"
      @click="toggleInventory"
      :class="[
        'w-full flex items-center gap-3 px-4 py-3 rounded-xl text-sm font-medium transition-colors duration-300',
        isInventoryActive
          ? 'text-primary bg-primary/10'
          : 'text-text-secondary hover:bg-white/50 hover:text-text-primary hover:shadow-sm',
      ]"
    >
      <svg
        class="w-5 h-5 shrink-0 transition-colors"
        :class="isInventoryActive ? 'text-primary' : 'text-text-secondary'"
        viewBox="0 0 24 24"
        fill="none"
        stroke="currentColor"
        stroke-width="2"
        stroke-linecap="round"
        stroke-linejoin="round"
      >
        <path d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
      </svg>

      <span>Inventory</span>

      <!-- Collapse chevron -->
      <svg
        class="w-4 h-4 ml-auto shrink-0 transition-transform duration-200"
        :class="open ? 'rotate-180' : ''"
        fill="none"
        stroke="currentColor"
        stroke-width="2.5"
        viewBox="0 0 24 24"
      >
        <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
      </svg>
    </button>

    <!-- Sub-menu Items -->
    <Transition
      enter-active-class="transition-[max-height,opacity] duration-200 ease-out overflow-hidden"
      enter-from-class="max-h-0 opacity-0"
      enter-to-class="max-h-96 opacity-100"
      leave-active-class="transition-[max-height,opacity] duration-150 ease-in overflow-hidden"
      leave-from-class="max-h-96 opacity-100"
      leave-to-class="max-h-0 opacity-0"
    >
      <div v-if="open" class="ml-4 pl-3 border-l-2 border-primary/20 space-y-0.5">

        <!-- Stock Opname -->
        <router-link
          to="/inventory/opnames"
          custom
          v-slot="{ navigate, href }"
        >
          <a
            :href="href"
            @click="navigate"
            :class="[
              'flex items-center gap-3 px-3 py-2 rounded-lg text-xs font-medium transition-colors duration-200',
              isOpnamesActive
                ? 'bg-primary text-surface shadow-sm'
                : 'text-text-secondary hover:bg-white/60 hover:text-text-primary',
            ]"
          >
            <svg class="w-4 h-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2" />
              <path d="M9 3h6v4H9zM9 12l2 2 4-4" />
            </svg>
            <span>Stock Opname</span>
          </a>
        </router-link>

        <!-- Stock Transfers -->
        <router-link
          to="/inventory/transfers"
          custom
          v-slot="{ navigate, href }"
        >
          <a
            :href="href"
            @click="navigate"
            :class="[
              'flex items-center gap-3 px-3 py-2 rounded-lg text-xs font-medium transition-colors duration-200',
              isTransfersActive
                ? 'bg-primary text-surface shadow-sm'
                : 'text-text-secondary hover:bg-white/60 hover:text-text-primary',
            ]"
          >
            <svg class="w-4 h-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M8 7h12m0 0l-3-3m3 3l-3 3M16 17H4m0 0l3 3m-3-3l3-3" />
            </svg>
            <span>Transfer Stok</span>
          </a>
        </router-link>

        <!-- Categories -->
        <router-link
          to="/inventory/categories"
          custom
          v-slot="{ isActive, navigate, href }"
        >
          <a
            :href="href"
            @click="navigate"
            :class="[
              'flex items-center gap-3 px-3 py-2 rounded-lg text-xs font-medium transition-colors duration-200',
              isActive
                ? 'bg-primary text-surface shadow-sm'
                : 'text-text-secondary hover:bg-white/60 hover:text-text-primary',
            ]"
          >
            <svg
              class="w-4 h-4 shrink-0"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="2"
              stroke-linecap="round"
              stroke-linejoin="round"
            >
              <path d="M3 7v10a2 2 0 002 2h14a2 2 0 002-2V9a2 2 0 00-2-2h-6l-2-2H5a2 2 0 00-2 2z" />
            </svg>
            <span>Categories</span>
          </a>
        </router-link>

        <!-- Raw Materials -->
        <router-link
          to="/inventory/materials"
          custom
          v-slot="{ isActive, navigate, href }"
        >
          <a
            :href="href"
            @click="navigate"
            :class="[
              'flex items-center gap-3 px-3 py-2 rounded-lg text-xs font-medium transition-colors duration-200',
              isActive
                ? 'bg-primary text-surface shadow-sm'
                : 'text-text-secondary hover:bg-white/60 hover:text-text-primary',
            ]"
          >
            <svg
              class="w-4 h-4 shrink-0"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="2"
              stroke-linecap="round"
              stroke-linejoin="round"
            >
              <path d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
            </svg>
            <span>Raw Materials</span>

            <!-- Low Stock Badge -->
            <span
              v-if="lowStockCount > 0"
              class="ml-auto px-1.5 py-0.5 rounded-full bg-error text-white text-[10px] font-bold shrink-0"
            >
              {{ lowStockCount > 99 ? '99+' : lowStockCount }}
            </span>
          </a>
        </router-link>

        <!-- Stock Movements -->
        <router-link
          to="/inventory/stock-movements"
          custom
          v-slot="{ isActive, navigate, href }"
        >
          <a
            :href="href"
            @click="navigate"
            :class="[
              'flex items-center gap-3 px-3 py-2 rounded-lg text-xs font-medium transition-colors duration-200',
              isActive
                ? 'bg-primary text-surface shadow-sm'
                : 'text-text-secondary hover:bg-white/60 hover:text-text-primary',
            ]"
          >
            <svg
              class="w-4 h-4 shrink-0"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="2"
              stroke-linecap="round"
              stroke-linejoin="round"
            >
              <path d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4" />
            </svg>
            <span>Stock Movements</span>
          </a>
        </router-link>

        <!-- Refund Restocks -->
        <router-link
          to="/inventory/refund-restocks"
          custom
          v-slot="{ isActive, navigate, href }"
        >
          <a
            :href="href"
            @click="navigate"
            data-testid="sidebar-refund-restocks"
            :class="[
              'flex items-center gap-3 px-3 py-2 rounded-lg text-xs font-medium transition-colors duration-200',
              isActive
                ? 'bg-primary text-surface shadow-sm'
                : 'text-text-secondary hover:bg-white/60 hover:text-text-primary',
            ]"
          >
            <svg class="w-4 h-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M3 12a9 9 0 0118 0M21 12a9 9 0 01-18 0" />
              <path d="M3 12H1m22 0h-2M12 3v2m0 14v2" />
            </svg>
            <span>Refund Restocks</span>
          </a>
        </router-link>

        <!-- Units & Conversions -->
        <router-link
          to="/inventory/units"
          custom
          v-slot="{ isActive, navigate, href }"
        >
          <a
            :href="href"
            @click="navigate"
            :class="[
              'flex items-center gap-3 px-3 py-2 rounded-lg text-xs font-medium transition-colors duration-200',
              isActive
                ? 'bg-primary text-surface shadow-sm'
                : 'text-text-secondary hover:bg-white/60 hover:text-text-primary',
            ]"
          >
            <svg
              class="w-4 h-4 shrink-0"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="2"
              stroke-linecap="round"
              stroke-linejoin="round"
            >
              <path d="M3 6l3 1m0 0l-3 9a5 5 0 006 0l-3-9m9 0l-3-9m3 9l3 9a5 5 0 006 0l-3-9m-6-1V4m0 2h4m-4 0H7" />
            </svg>
            <span>Satuan &amp; Konversi</span>
          </a>
        </router-link>

        <!-- Cost Approvals (admin/manager) -->
        <router-link
          v-if="canReviewCostApprovals"
          to="/inventory/cost-approvals"
          custom
          v-slot="{ isActive, navigate, href }"
        >
          <a
            :href="href"
            @click="navigate"
            :class="[
              'flex items-center gap-3 px-3 py-2 rounded-lg text-xs font-medium transition-colors duration-200',
              isActive
                ? 'bg-primary text-surface shadow-sm'
                : 'text-text-secondary hover:bg-white/60 hover:text-text-primary',
            ]"
          >
            <svg
              class="w-4 h-4 shrink-0"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="2"
              stroke-linecap="round"
              stroke-linejoin="round"
            >
              <path d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z" />
            </svg>
            <span>Persetujuan Biaya</span>

            <!-- Pending approval badge -->
            <span
              v-if="pendingApprovalCount > 0"
              class="ml-auto px-1.5 py-0.5 rounded-full bg-warning/20 text-text-primary border border-warning/40 text-[10px] font-bold shrink-0"
              :aria-label="`${pendingApprovalCount} pengajuan menunggu`"
            >
              {{ pendingApprovalCount > 99 ? '99+' : pendingApprovalCount }}
            </span>
          </a>
        </router-link>

      </div>
    </Transition>

  </div>
</template>
