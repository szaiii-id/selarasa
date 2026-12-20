<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { storeToRefs } from 'pinia';
import { useCostApprovalStore } from '@/features/inventory/approvals/stores/costApprovalStore';
import { useUnitStore } from '@/features/inventory/units/stores/unitStore';
import { useAuthStore } from '@/shared/stores/authStore';
import { useTableFilters } from '@/shared/composables/useTableFilters';
import { useModal } from '@/shared/composables/useModal';
import {
  DEFAULT_COST_VARIANCE_THRESHOLD,
  type MovementRequestFilterState,
  type MovementRequestStatus,
  type StockMovementRequest,
} from '@/features/inventory/approvals/types/approval';
import {
  formatApiPercent,
  parseApiDecimal,
} from '@/features/inventory/shared/utils/inventoryNumber';

import CostApprovalPageHeader from '@/features/inventory/approvals/components/CostApprovalPageHeader.vue';
import CostApprovalStatusTabs from '@/features/inventory/approvals/components/CostApprovalStatusTabs.vue';
import CostApprovalTable from '@/features/inventory/approvals/components/CostApprovalTable.vue';
import CostApprovalPagination from '@/features/inventory/approvals/components/CostApprovalPagination.vue';
import CostApprovalReviewModal from '@/features/inventory/approvals/components/CostApprovalReviewModal.vue';
import CostApprovalSettingsModal from '@/features/inventory/approvals/components/CostApprovalSettingsModal.vue';

const DEFAULT_PER_PAGE = 15;

// ==========================================
// STORES
// ==========================================
const approvalStore = useCostApprovalStore();
const unitStore = useUnitStore();
const authStore = useAuthStore();

const {
  requests,
  pagination,
  pendingCount,
  settings,
  isLoading,
  errorMessage,
  isReviewing,
  reviewErrors,
  reviewErrorMessage,
  isLoadingSettings,
  isSavingSettings,
  settingsErrors,
  settingsErrorMessage,
} = storeToRefs(approvalStore);

const { units } = storeToRefs(unitStore);

const canManageSettings = computed(() => authStore.user?.role === 'admin');

// ==========================================
// UNIT LABELS (input_unit_id → kode)
// ==========================================
const unitLabels = computed<Record<number, string>>(() =>
  Object.fromEntries(units.value.map((unit) => [unit.id, unit.code])),
);

// ==========================================
// THRESHOLD
// ==========================================
const thresholdPercent = computed(
  () =>
    parseApiDecimal(settings.value?.cost_variance_threshold_percent ?? null) ??
    DEFAULT_COST_VARIANCE_THRESHOLD,
);

// ==========================================
// FILTERS (URL-synced)
// ==========================================
const loadRequests = (): void => {
  approvalStore.fetchRequests({
    status: filters.status || undefined,
    page: filters.page,
    per_page: DEFAULT_PER_PAGE,
  });
};

const { filters, applyFilters, changePage } = useTableFilters<MovementRequestFilterState>(
  { status: 'pending', page: 1 },
  loadRequests,
);

watch(
  () => filters.status,
  () => applyFilters(),
);

const setStatus = (status: MovementRequestStatus | ''): void => {
  filters.status = status;
};

// ==========================================
// PAGINATION
// ==========================================
const prevPage = (): void => {
  if (pagination.value.current_page > 1) {
    changePage(pagination.value.current_page - 1);
  }
};

const nextPage = (): void => {
  if (pagination.value.current_page < pagination.value.last_page) {
    changePage(pagination.value.current_page + 1);
  }
};

// ==========================================
// MODALS & NOTICE
// ==========================================
const reviewModal = useModal<StockMovementRequest | null>(null);
const settingsModal = useModal<null>(null);
const notice = ref<string | null>(null);

const openReview = (request: StockMovementRequest): void => {
  approvalStore.clearReviewErrors();
  reviewModal.open(request);
};

const openSettings = async (): Promise<void> => {
  approvalStore.clearSettingsErrors();
  settingsModal.open();

  if (!settings.value) {
    await approvalStore.fetchSettings();
  }
};

const handleApprove = async ({ id, note }: { id: number; note: string }): Promise<void> => {
  const success = await approvalStore.approveRequest(id, note);
  if (!success) return;

  reviewModal.close();
  notice.value = 'Pengajuan disetujui. Movement sudah tercatat di ledger.';
  loadRequests();
};

const handleReject = async ({ id, note }: { id: number; note: string }): Promise<void> => {
  const success = await approvalStore.rejectRequest(id, note);
  if (!success) return;

  reviewModal.close();
  notice.value = 'Pengajuan ditolak dan catatan review tersimpan.';
  loadRequests();
};

const handleSaveSettings = async (thresholdPercentValue: number): Promise<void> => {
  const success = await approvalStore.updateSettings(thresholdPercentValue);
  if (!success) return;

  settingsModal.close();
  notice.value = `Ambang deviasi diperbarui menjadi ${formatApiPercent(thresholdPercentValue)}.`;
};

// ==========================================
// LIFECYCLE
// ==========================================
onMounted(() => {
  loadRequests();
  approvalStore.refreshPendingCount();
  approvalStore.fetchSettings();

  if (units.value.length === 0) {
    unitStore.fetchUnits({ all: 'true' });
  }
});
</script>

<template>
  <div class="flex flex-col gap-6 pb-12">
    <!-- ========================================== -->
    <!-- PAGE HEADER                                -->
    <!-- ========================================== -->
    <CostApprovalPageHeader
      :can-manage-settings="canManageSettings"
      :is-refreshing="isLoading"
      @open-settings="openSettings"
      @refresh="loadRequests"
    />

    <!-- ========================================== -->
    <!-- NOTICE                                     -->
    <!-- ========================================== -->
    <div
      v-if="notice"
      role="status"
      class="p-4 rounded-2xl bg-success/5 border border-success/20 text-xs text-success flex items-start gap-2"
    >
      <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" />
      </svg>
      <span class="flex-1">{{ notice }}</span>
      <button
        type="button"
        aria-label="Tutup notifikasi"
        class="shrink-0 p-0.5 rounded hover:bg-success/10 outline-none focus-visible:ring-2 focus-visible:ring-success/40"
        @click="notice = null"
      >
        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
        </svg>
      </button>
    </div>

    <!-- ========================================== -->
    <!-- THRESHOLD BANNER                           -->
    <!-- ========================================== -->
    <section
      aria-label="Ambang deviasi biaya"
      class="p-4 rounded-2xl bg-info/5 border border-info/20 text-xs text-info flex items-start gap-3"
    >
      <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
      </svg>
      <div class="min-w-0 flex-1">
        <p>
          Ambang deviasi biaya saat ini
          <strong class="font-bold">{{ formatApiPercent(thresholdPercent) }}</strong>.
          Pembelian dari staf gudang di atas ambang ini menunggu persetujuan admin/manager.
        </p>
        <p v-if="settingsErrorMessage" class="mt-1 text-[11px] text-warning flex items-center gap-2 flex-wrap">
          {{ settingsErrorMessage }}
          <button
            type="button"
            class="font-bold underline underline-offset-2 hover:no-underline outline-none focus-visible:ring-2 focus-visible:ring-warning/40 rounded"
            @click="approvalStore.fetchSettings()"
          >
            Coba lagi
          </button>
        </p>
        <p v-else-if="!canManageSettings" class="mt-1 text-[11px] text-text-secondary">
          Hanya admin yang dapat mengubah ambang ini.
        </p>
      </div>
    </section>

    <!-- ========================================== -->
    <!-- STATUS FILTER                              -->
    <!-- ========================================== -->
    <div class="flex items-center justify-between gap-3 flex-wrap">
      <CostApprovalStatusTabs
        :status="filters.status"
        :pending-count="pendingCount"
        @update:status="setStatus"
      />
      <p class="text-[11px] text-text-secondary">
        Menampilkan {{ requests.length }} dari {{ pagination.total }} pengajuan
      </p>
    </div>

    <!-- ========================================== -->
    <!-- TABLE CARD                                 -->
    <!-- ========================================== -->
    <div class="glass rounded-3xl shadow-sm flex flex-col relative min-h-[300px] overflow-hidden">
      <CostApprovalTable
        :requests="requests"
        :is-loading="isLoading"
        :error-message="errorMessage"
        :unit-labels="unitLabels"
        :threshold-percent="thresholdPercent"
        @review="openReview"
        @retry="loadRequests"
      />

      <CostApprovalPagination
        :current-page="pagination.current_page"
        :last-page="pagination.last_page"
        :total="pagination.total"
        @prev="prevPage"
        @next="nextPage"
      />
    </div>

    <!-- ========================================== -->
    <!-- REVIEW MODAL                               -->
    <!-- ========================================== -->
    <CostApprovalReviewModal
      :is-open="reviewModal.isOpen.value"
      :request="reviewModal.data.value"
      :unit-labels="unitLabels"
      :threshold-percent="thresholdPercent"
      :is-submitting="isReviewing"
      :errors="reviewErrors"
      :server-error="reviewErrorMessage"
      @close="reviewModal.close()"
      @approve="handleApprove"
      @reject="handleReject"
    />

    <!-- ========================================== -->
    <!-- SETTINGS MODAL (admin)                     -->
    <!-- ========================================== -->
    <CostApprovalSettingsModal
      v-if="canManageSettings"
      :is-open="settingsModal.isOpen.value"
      :setting="settings"
      :is-loading="isLoadingSettings"
      :is-saving="isSavingSettings"
      :errors="settingsErrors"
      :server-error="settingsErrorMessage"
      @close="settingsModal.close()"
      @save="handleSaveSettings"
      @retry="approvalStore.fetchSettings()"
    />
  </div>
</template>
