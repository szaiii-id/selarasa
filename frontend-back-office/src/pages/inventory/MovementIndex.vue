<script setup lang="ts">
import { onMounted, watch, computed, ref } from 'vue';
import { RouterLink } from 'vue-router';
import { storeToRefs } from 'pinia';
import { useStockMovementStore } from '@/features/inventory/movements/stores/stockMovementStore';
import { useCostApprovalStore } from '@/features/inventory/approvals/stores/costApprovalStore';
import { useRawMaterialStore } from '@/features/inventory/materials/stores/rawMaterialStore';
import { useUnitStore } from '@/features/inventory/units/stores/unitStore';
import { useAuthStore } from '@/shared/stores/authStore';
import { getMovementTypeMeta, movementCategory } from '@/features/inventory/movements/utils/movementTypeMeta';
import { createIdempotencyKey } from '@/shared/utils/idempotencyKey';
import { useTableFilters } from '@/shared/composables/useTableFilters';
import { useModal } from '@/shared/composables/useModal';
import type {
  StockMovement,
  StockMovementPayload,
  StockMovementFilterState,
} from '@/features/inventory/types/inventory';

// ==========================================
// COMPONENTS
// ==========================================
import MovementPageHeader from '@/features/inventory/movements/components/MovementPageHeader.vue';
import MovementSummaryCards from '@/features/inventory/movements/components/MovementSummaryCards.vue';
import MovementFilterBar from '@/features/inventory/movements/components/MovementFilterBar.vue';
import MovementTable from '@/features/inventory/movements/components/MovementTable.vue';
import MovementPagination from '@/features/inventory/movements/components/MovementPagination.vue';
import MovementFormModal from '@/features/inventory/movements/components/MovementFormModal.vue';
import MovementDetailModal from '@/features/inventory/movements/components/MovementDetailModal.vue';
import MovementReversalModal from '@/features/inventory/movements/components/MovementReversalModal.vue';
import SuccessModal from '@/shared/components/common/SuccessModal.vue';

// ==========================================
// STORES
// ==========================================
const movementStore = useStockMovementStore();
const approvalStore = useCostApprovalStore();
const materialStore = useRawMaterialStore();
const unitStore = useUnitStore();
const authStore = useAuthStore();

const userRole = computed(() => authStore.user?.role ?? null);
const canReverse = computed(
  () => userRole.value === 'admin' || userRole.value === 'manager'
);
// DL-01: inventory receives quantity-only movement rows; the cost_source
// field and its client-side filter must not be offered to that role.
const canViewCostSource = computed(
  () => userRole.value === 'admin' || userRole.value === 'manager'
);

const {
  movements,
  isLoading,
  errorMessage,
  validationErrors,
  pagination,
  isReversing,
  reverseErrors,
  reverseErrorMessage,
} = storeToRefs(movementStore);

const { units } = storeToRefs(unitStore);

/** Peta input_unit_id → kode satuan untuk kolom qty. */
const unitLabels = computed<Record<number, string>>(() =>
  Object.fromEntries(units.value.map((unit) => [unit.id, unit.code]))
);

// ==========================================
// MATERIAL OPTIONS (for filter & form)
// ==========================================
const materialOptions = computed(() =>
  materialStore.materials.map((m) => ({
    value: m.id,
    label: m.name,
    sku: m.sku,
    unit: m.unit,
    currentStock: Number(m.current_stock),
    minimumStock: Number(m.minimum_stock),
    isLowStock: m.is_low_stock,
    isActive: m.is_active,
  }))
);

const loadMaterialOptions = async () => {
  if (materialStore.materials.length > 0) return; // Cached
  await materialStore.fetchMaterials({
    is_active: true,
    per_page: 100,
    page: 1,
  });
};

// ==========================================
// SUMMARY COMPUTED (page-scoped)
// ==========================================
const summary = computed(() => {
  let totalIn = 0;
  let totalOut = 0;
  let totalAdjustments = 0;

  visibleMovements.value.forEach((m) => {
    const category = movementCategory(m.movement_type);
    if (category === 'in') totalIn++;
    else if (category === 'out') totalOut++;
    else totalAdjustments++;
  });

  return {
    total: pagination.value.total,
    inToday: totalIn,
    outToday: totalOut,
    adjustments: totalAdjustments,
  };
});

// ==========================================
// FILTERS (URL-synced)
// ==========================================
const loadMovements = () => {
  movementStore.fetchMovements({
    raw_material_id: filters.raw_material_id || undefined,   // ✅ FIX: bukan filters.value.X
    movement_type: filters.movement_type || undefined,       // ✅
    start_date: filters.start_date || undefined,             // ✅
    end_date: filters.end_date || undefined,                 // ✅
    page: filters.page,                                       // ✅
    per_page: pagination.value.per_page,
  });
};

const { filters, applyFilters, changePage, syncToUrl } = useTableFilters<StockMovementFilterState>(
  {
    raw_material_id: '',
    movement_type: '',
    cost_source: '',
    start_date: '',
    end_date: '',
    page: 1,
  },
  loadMovements
);

// ==========================================
// CLIENT-SIDE COST SOURCE FILTER
// ==========================================
// Endpoint index belum menerima cost_source, jadi filter ini hanya
// menyaring baris yang sudah dimuat pada halaman aktif.
const visibleMovements = computed(() =>
  !canViewCostSource.value || filters.cost_source === ''
    ? movements.value
    : movements.value.filter((m) => m.cost_source === filters.cost_source)
);

// Watch filter changes → debounced apply
// Serialize to string so Vue compares by value (not by array reference)
watch(
  () =>
    [
      filters.raw_material_id,    // ✅ FIX
      filters.movement_type,      // ✅
      filters.start_date,         // ✅
      filters.end_date,           // ✅
    ].join('|'),
  () => applyFilters()
);

// cost_source hanya menyaring di klien: simpan ke URL tanpa fetch ulang.
watch(() => filters.cost_source, () => syncToUrl());

// ==========================================
// MODALS
// ==========================================
const formModal = useModal<StockMovement | null>(null);
const detailModal = useModal<StockMovement | null>(null);
const reversalModal = useModal<StockMovement | null>(null);

/**
 * Idempotency key dipertahankan selama modal reversal terbuka supaya retry
 * setelah timeout tidak membalik movement dua kali.
 */
const reversalKey = ref<string | null>(null);

/**
 * Idempotency key yang sama dipakai ulang saat submit movement gagal
 * (mis. timeout) lalu dicoba lagi, supaya backend tidak mencatat dua baris.
 */
const movementKey = ref<string | null>(null);

const notice = ref<{ tone: 'success' | 'info'; message: string } | null>(null);
const highlightedId = ref<number | null>(null);
const pendingFocusId = ref<number | null>(null);

const successModal = useModal({
  title: '',
  message: '',
});

// ==========================================
// PAGINATION
// ==========================================
const prevPage = () => {
  if (pagination.value.current_page > 1) {
    changePage(pagination.value.current_page - 1);
  }
};

const nextPage = () => {
  if (pagination.value.current_page < pagination.value.last_page) {
    changePage(pagination.value.current_page + 1);
  }
};

// ==========================================
// DATE PRESET HELPERS
// ==========================================
const setDatePreset = (preset: 'today' | '7d' | '30d') => {
  const today = new Date();
  const endDate = today.toISOString().slice(0, 10);
  let startDate = endDate;

  if (preset === '7d') {
    const d = new Date(today);
    d.setDate(d.getDate() - 6);
    startDate = d.toISOString().slice(0, 10);
  } else if (preset === '30d') {
    const d = new Date(today);
    d.setDate(d.getDate() - 29);
    startDate = d.toISOString().slice(0, 10);
  }

  filters.start_date = startDate;   // ✅ FIX
  filters.end_date = endDate;       // ✅
};

const clearDateFilter = () => {
  filters.start_date = '';          // ✅ FIX
  filters.end_date = '';            // ✅
};

// ==========================================
// ACTIONS: MODAL
// ==========================================
const handleAddMovement = async () => {
  movementStore.clearErrors();
  movementKey.value = createIdempotencyKey();
  await loadMaterialOptions();
  formModal.open(null);
};

const handleViewMovement = (movement: StockMovement) => {
  highlightedId.value = movement.id;
  detailModal.open(movement);
};

// ==========================================
// REVERSAL / KOREKSI
// ==========================================
const openReversal = (movement: StockMovement) => {
  movementStore.clearReverseErrors();
  detailModal.close();
  reversalKey.value = createIdempotencyKey();
  reversalModal.open(movement);
};

const closeReversal = () => {
  if (isReversing.value) return;
  reversalModal.close();
  reversalKey.value = null;
};

const handleConfirmReversal = async (reason: string) => {
  const movement = reversalModal.data.value;
  if (!movement || !reversalKey.value) return;

  const result = await movementStore.reverseMovement(
    movement.id,
    reason,
    reversalKey.value
  );

  if (!result) return;

  reversalModal.close();
  reversalKey.value = null;

  notice.value = result.wacRecalculated
    ? {
        tone: 'info',
        message:
          'Reversal tercatat. WAC dihitung ulang karena sudah ada pergerakan setelah movement asal.',
      }
    : {
        tone: 'success',
        message: 'Reversal tercatat. Saldo dan nilai persediaan sudah dikoreksi.',
      };

  loadMovements();
};

// ==========================================
// TAUTAN SILANG ASAL ↔ REVERSAL
// ==========================================
const handleFocusMovement = (payload: {
  id: number;
  rawMaterialId: number | null;
}) => {
  const target = movements.value.find((m) => m.id === payload.id);

  if (target) {
    highlightedId.value = target.id;
    detailModal.open(target);
    return;
  }

  // Baris tidak ada di halaman ini: sempitkan daftar ke REVERSAL bahan yang
  // sama, lalu buka detailnya otomatis begitu hasil fetch tiba.
  pendingFocusId.value = payload.id;
  filters.movement_type = 'REVERSAL';
  filters.cost_source = '';

  if (payload.rawMaterialId) {
    filters.raw_material_id = payload.rawMaterialId;
  }

  notice.value = {
    tone: 'info',
    message: `Baris #${payload.id} tidak ada di halaman ini. Menampilkan daftar REVERSAL untuk bahan terkait...`,
  };
};

watch(movements, (list) => {
  if (pendingFocusId.value === null) return;

  const target = list.find((m) => m.id === pendingFocusId.value);
  if (!target) return;

  highlightedId.value = target.id;
  detailModal.open(target);
  pendingFocusId.value = null;
});

const handleFormSubmit = async (payload: StockMovementPayload) => {
  const idempotencyKey = movementKey.value ?? (movementKey.value = createIdempotencyKey());
  const success = await movementStore.createMovement(payload, idempotencyKey);

  if (!success) return;

  // Tersimpan (201) atau menunggu approval (202): kunci ini sudah terpakai.
  movementKey.value = null;
  formModal.close();

  // 202: pengajuan tersimpan tetapi stok belum berubah (menunggu approval).
  if (movementStore.lastCreateOutcome?.status === 202) {
    const requestId = movementStore.lastCreateOutcome.pendingRequestId;

    notice.value = {
      tone: 'info',
      message: requestId
        ? `Menunggu persetujuan admin/manager (pengajuan #${requestId}). Stok belum berubah.`
        : 'Menunggu persetujuan admin/manager. Stok belum berubah.',
    };

    // Segarkan badge/antrean approval tanpa mengganggu halaman.
    void approvalStore.refreshPendingCount();
    return;
  }

  const typeLabel =
    payload.movement_type === ''
      ? 'Movement'
      : getMovementTypeMeta(payload.movement_type).title;
  const quantityText = payload.input_qty ?? payload.quantity ?? '';

  successModal.open({
    title: 'Movement Tercatat',
    message: `${typeLabel} sejumlah ${quantityText} berhasil dicatat.`,
  });

  loadMovements();
};

const handleSuccessModalClose = () => {
  successModal.close();
};

// ==========================================
// LIFECYCLE
// ==========================================
onMounted(() => {
  loadMovements();
  loadMaterialOptions();

  // Satuan dipakai untuk memetakan input_unit_id dan satuan dasar di tabel.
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
    <MovementPageHeader @add="handleAddMovement" />

    <div class="-mt-3 flex justify-end">
      <RouterLink
        to="/reports/inventory"
        data-testid="inventory-report-shortcut"
        class="inline-flex items-center gap-1.5 rounded-xl border border-custom-border bg-surface px-3 py-1.5 text-[11px] font-bold text-primary hover:bg-primary/5"
      >
        Laporan Inventory
      </RouterLink>
    </div>

    <!-- ========================================== -->
    <!-- IMMUTABLE BANNER                           -->
    <!-- ========================================== -->
    <div class="p-4 rounded-2xl bg-info/5 border border-info/20 text-xs text-info flex gap-3">
      <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
      </svg>
      <div>
        <strong class="block mb-0.5">Immutable Audit Trail</strong>
        Data mutasi tidak dapat diedit atau dihapus. Koreksi kesalahan dilakukan lewat baris
        <strong>REVERSAL</strong> baru tanpa mengubah baris asli.
      </div>
    </div>

    <!-- ========================================== -->
    <!-- NOTICE                                     -->
    <!-- ========================================== -->
    <div
      v-if="notice"
      role="status"
      class="p-4 rounded-2xl border text-xs flex items-start gap-2"
      :class="
        notice.tone === 'success'
          ? 'bg-success/5 border-success/20 text-success'
          : 'bg-info/5 border-info/20 text-info'
      "
    >
      <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
        <path v-if="notice.tone === 'success'" stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" />
        <path v-else stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
      </svg>
      <span class="flex-1">{{ notice.message }}</span>
      <button
        type="button"
        aria-label="Tutup notifikasi"
        class="shrink-0 p-0.5 rounded hover:bg-black/5 outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
        @click="notice = null"
      >
        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
        </svg>
      </button>
    </div>

    <!-- ========================================== -->
    <!-- SUMMARY CARDS                              -->
    <!-- ========================================== -->
    <MovementSummaryCards
      :total="summary.total"
      :in-count="summary.inToday"
      :out-count="summary.outToday"
      :adjustment-count="summary.adjustments"
    />

    <!-- ========================================== -->
    <!-- FILTER BAR                                 -->
    <!-- ========================================== -->
    <MovementFilterBar
      v-model:raw-material-id="filters.raw_material_id"
      v-model:movement-type="filters.movement_type"
      v-model:cost-source="filters.cost_source"
      v-model:start-date="filters.start_date"
      v-model:end-date="filters.end_date"
      :material-options="materialOptions"
      :show-cost-source="canViewCostSource"
      @preset-today="setDatePreset('today')"
      @preset-7d="setDatePreset('7d')"
      @preset-30d="setDatePreset('30d')"
      @clear-dates="clearDateFilter"
    />

    <!-- ========================================== -->
    <!-- TABLE CARD                                 -->
    <!-- ========================================== -->
    <div class="glass rounded-3xl shadow-sm flex flex-col relative min-h-[300px] overflow-hidden">

      <MovementTable
        :movements="visibleMovements"
        :is-loading="isLoading"
        :error-message="errorMessage"
        :unit-labels="unitLabels"
        :can-reverse="canReverse"
        :highlighted-id="highlightedId"
        @view="handleViewMovement"
        @reverse="openReversal"
        @focus-movement="handleFocusMovement"
        @retry="loadMovements"
      />

      <MovementPagination
        :current-page="pagination.current_page"
        :last-page="pagination.last_page"
        :total="pagination.total"
        @prev="prevPage"
        @next="nextPage"
      />
    </div>

    <!-- ========================================== -->
    <!-- FORM MODAL (CREATE ONLY)                   -->
    <!-- ========================================== -->
    <MovementFormModal
      :is-open="formModal.isOpen.value"
      :is-loading="isLoading"
      :material-options="materialOptions"
      :errors="validationErrors"
      :user-role="userRole"
      @close="formModal.close()"
      @submit="handleFormSubmit"
    />

    <!-- ========================================== -->
    <!-- DETAIL MODAL (READ-ONLY)                   -->
    <!-- ========================================== -->
    <MovementDetailModal
      :is-open="detailModal.isOpen.value"
      :movement="detailModal.data.value"
      :unit-labels="unitLabels"
      :can-reverse="canReverse"
      @close="detailModal.close()"
      @reverse="openReversal"
      @focus-movement="handleFocusMovement"
    />

    <!-- ========================================== -->
    <!-- REVERSAL MODAL (admin/manager)             -->
    <!-- ========================================== -->
    <MovementReversalModal
      :is-open="reversalModal.isOpen.value"
      :movement="reversalModal.data.value"
      :unit-labels="unitLabels"
      :is-submitting="isReversing"
      :errors="reverseErrors"
      :server-error="reverseErrorMessage"
      @close="closeReversal"
      @confirm="handleConfirmReversal"
    />

    <!-- ========================================== -->
    <!-- SUCCESS MODAL                              -->
    <!-- ========================================== -->
    <SuccessModal
      :is-open="successModal.isOpen.value"
      :title="successModal.data.value?.title || ''"
      :message="successModal.data.value?.message || ''"
      @close="handleSuccessModalClose"
    />

  </div>
</template>