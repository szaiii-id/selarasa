<script setup lang="ts">
import { onMounted, watch, computed } from 'vue';
import { storeToRefs } from 'pinia';
import { useRawMaterialStore } from '@/features/inventory/materials/stores/rawMaterialStore';
import { useUnitStore } from '@/features/inventory/units/stores/unitStore';
import { useTableFilters } from '@/shared/composables/useTableFilters';
import { useModal } from '@/shared/composables/useModal';
import { useCategoryOptions } from '@/features/inventory/categories/composables/useCategoryOptions';
import { useAuthStore } from '@/shared/stores/authStore';
import { parseApiDecimal } from '@/features/inventory/shared/utils/inventoryNumber';
import type {
  RawMaterial,
  RawMaterialPayload,
  RawMaterialFilterState,
} from '@/features/inventory/types/inventory';

import MaterialPageHeader from '@/features/inventory/materials/components/MaterialPageHeader.vue';
import MaterialSummaryCards from '@/features/inventory/materials/components/MaterialSummaryCards.vue';
import MaterialFilterBar from '@/features/inventory/materials/components/MaterialFilterBar.vue';
import MaterialTable from '@/features/inventory/materials/components/MaterialTable.vue';
import MaterialPagination from '@/features/inventory/materials/components/MaterialPagination.vue';
import MaterialFormModal from '@/features/inventory/materials/components/MaterialFormModal.vue';
import MaterialViewDrawer from '@/features/inventory/materials/components/MaterialViewDrawer.vue';
import MaterialLegend from '@/features/inventory/materials/components/MaterialLegend.vue';
import SuccessModal from '@/shared/components/common/SuccessModal.vue';

const DEFAULT_PER_PAGE = 15;

// ==========================================
// STORES
// ==========================================
const materialStore = useRawMaterialStore();
const {
  materials,
  isLoading,
  fetchError,
  errorMessage,
  validationErrors,
  affectedVariants,
  pagination,
  valuationSummary,
  isLoadingValuation,
} = storeToRefs(materialStore);

const authStore = useAuthStore();

// WAC, nilai stok, dan total valuasi hanya untuk admin/manager.
const canViewValuation = computed(
  () => authStore.user?.role === 'admin' || authStore.user?.role === 'manager'
);

// Ringkasan outlet dari endpoint valuasi; fallback ke jumlah halaman ini
// bila endpoint belum termuat / gagal.
const pageInventoryValue = computed(() =>
  materials.value.reduce(
    (sum, material) => sum + (parseApiDecimal(material.inventory_value) ?? 0),
    0
  )
);

const totalInventoryValue = computed(
  () =>
    parseApiDecimal(valuationSummary.value?.total_inventory_value) ??
    pageInventoryValue.value
);

const unitStore = useUnitStore();
const {
  units: unitMasterOptions,
  materialUnits,
  materialHasMovements,
  globalConversions,
} = storeToRefs(unitStore);

const { options: categoryOptions, load: loadCategoryOptions } = useCategoryOptions();

// ==========================================
// SUMMARY (page-scoped)
// ==========================================
const summary = computed(() => {
  const total = pagination.value.total;
  let active = 0;
  let lowStock = 0;
  let outOfStock = 0;

  materials.value.forEach((m) => {
    if (m.is_active) active++;
    if (!m.is_active) return;
    const stock = Number(m.current_stock);
    const minimum = Number(m.minimum_stock);
    if (stock === 0) outOfStock++;
    else if (stock <= minimum) lowStock++;
  });

  return { total, active, lowStock, outOfStock };
});

// ==========================================
// FETCH CALLBACK
// ==========================================
const loadMaterials = () => {
  const params: Record<string, string | number | boolean> = {
    page: filters.page,
    per_page: DEFAULT_PER_PAGE,
  };

  if (filters.search) params.search = filters.search;
  if (filters.category_id !== '') params.category_id = filters.category_id;

  // Boolean filters: only send when explicitly set (not default '')
  if (filters.is_active !== '') params.is_active = filters.is_active;
  if (filters.is_low_stock !== '') params.is_low_stock = filters.is_low_stock;
  if (filters.is_out_of_stock !== '') params.is_out_of_stock = filters.is_out_of_stock;

  materialStore.fetchMaterials(params);
};

// ==========================================
// FILTERS (URL-synced, restored from URL)
// ==========================================
const { filters, applyFilters, changePage } = useTableFilters<RawMaterialFilterState>(
  {
    search: '',
    category_id: '',
    is_active: '',
    is_low_stock: '',
    is_out_of_stock: '',
    page: 1,
  },
  loadMaterials
);

// ==========================================
// WATCH: DEBOUNCED FILTER APPLY
// ==========================================
// Serialize filter values to a string so Vue compares by value,
// not by array reference (which always differs → infinite loop).
watch(
  () =>
    [
      filters.search,
      filters.category_id,
      filters.is_active,
      filters.is_low_stock,
      filters.is_out_of_stock,
    ].join('|'),
  () => applyFilters()
);

// ==========================================
// MODALS
// ==========================================
const formModal = useModal<RawMaterial | null>(null);
const drawer = useModal<RawMaterial | null>(null);
const successModal = useModal({ title: '', message: '' });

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
// STOCK FILTER (batched mutation)
// ==========================================
const handleStockFilterChange = (value: '' | 'low_stock' | 'out_of_stock') => {
  // Single-pass assignment — Vue batches these into one reactive update,
  // so the watcher fires only once.
  filters.is_low_stock = value === 'low_stock' ? true : '';
  filters.is_out_of_stock = value === 'out_of_stock' ? true : '';
};

// ==========================================
// MATERIAL ACTIONS
// ==========================================
const handleAddMaterial = async () => {
  materialStore.clearErrors();
  unitStore.clearErrors();
  unitStore.clearMaterialContext();
  await Promise.all([
    loadCategoryOptions(),
    unitStore.fetchUnits({ all: 'true' }),
    unitStore.fetchGlobalConversions(),
  ]);
  formModal.open(null);
};

const handleEditMaterial = async (material: RawMaterial) => {
  materialStore.clearErrors();
  unitStore.clearErrors();
  await Promise.all([
    loadCategoryOptions(),
    unitStore.fetchUnits({ all: 'true' }),
    unitStore.fetchMaterialContext(material.id),
  ]);
  formModal.open(material);
};

const handleViewMaterial = (material: RawMaterial) => {
  drawer.open(material);
};

// The table's retry state can come from a mutation (409) or the list fetch:
// clear both, then reload.
const handleRetryMaterials = () => {
  materialStore.clearErrors();
  loadMaterials();
};

const handleFormSubmit = async (payload: RawMaterialPayload) => {
  const isEditing = !!formModal.data.value;

  let success = false;
  if (isEditing) {
    success = await materialStore.updateMaterial(formModal.data.value!.id, payload);
  } else {
    const created = await materialStore.createMaterial(payload);
    success = !!created;
  }

  if (success) {
    const materialName = payload.name;
    formModal.close();

    successModal.open({
      title: isEditing ? 'Material Updated' : 'Material Created',
      message: isEditing
        ? `Material "${materialName}" has been successfully updated.`
        : `Material "${materialName}" has been successfully created with 0 stock. Use Stock Movements to add stock.`,
    });

    loadMaterials();
    if (canViewValuation.value) materialStore.fetchValuationSummary();
  }
};

const handleSuccessModalClose = () => {
  successModal.close();
};

// ==========================================
// LIFECYCLE
// ==========================================
onMounted(() => {
  // Filters are already hydrated from URL inside useTableFilters.
  // Just trigger the initial fetch.
  loadMaterials();
  loadCategoryOptions();

  // Nilai total outlet hanya untuk admin/manager; inventory tidak memanggil
  // endpoint ini sama sekali.
  if (canViewValuation.value) {
    materialStore.fetchValuationSummary();
  }
});
</script>

<template>
  <div class="flex flex-col gap-6 pb-12">

    <!-- ========================================== -->
    <!-- PAGE HEADER                                -->
    <!-- ========================================== -->
    <MaterialPageHeader
      :low-stock-count="summary.lowStock"
      @add="handleAddMaterial"
    />

    <!-- ========================================== -->
    <!-- SUMMARY CARDS                              -->
    <!-- ========================================== -->
    <MaterialSummaryCards
      :total="summary.total"
      :active="summary.active"
      :low-stock="summary.lowStock"
      :out-of-stock="summary.outOfStock"
      :can-view-valuation="canViewValuation"
      :total-inventory-value="totalInventoryValue"
      :valuation-summary="valuationSummary"
      :is-loading-valuation="isLoadingValuation"
    />

    <!-- ========================================== -->
    <!-- FILTER BAR                                 -->
    <!-- ========================================== -->
    <MaterialFilterBar
      :search="filters.search"
      :category-id="filters.category_id"
      :is-active="filters.is_active"
      :is-low-stock="filters.is_low_stock"
      :is-out-of-stock="filters.is_out_of_stock"
      :category-options="categoryOptions"
      @update:search="(val: string) => filters.search = val"
      @update:category-id="(val: number | '') => filters.category_id = val"
      @update:is-active="(val: boolean | '') => filters.is_active = val"
      @update:stock-filter="handleStockFilterChange"
    />

    <!-- ========================================== -->
    <!-- TABLE CARD                                 -->
    <!-- ========================================== -->
    <div class="glass rounded-3xl shadow-sm flex flex-col relative min-h-[300px] overflow-hidden">

      <MaterialTable
        :materials="materials"
        :is-loading="isLoading"
        :error-message="fetchError ?? errorMessage"
        :can-view-valuation="canViewValuation"
        @view="handleViewMaterial"
        @edit="handleEditMaterial"
        @retry="handleRetryMaterials"
      />

      <MaterialPagination
        :current-page="pagination.current_page"
        :last-page="pagination.last_page"
        :total="pagination.total"
        @prev="prevPage"
        @next="nextPage"
      />
    </div>

    <!-- ========================================== -->
    <!-- LEGEND                                     -->
    <!-- ========================================== -->
    <MaterialLegend />

    <!-- ========================================== -->
    <!-- FORM MODAL                                 -->
    <!-- ========================================== -->
    <MaterialFormModal
      :is-open="formModal.isOpen.value"
      :is-loading="isLoading"
      :material-to-edit="formModal.data.value"
      :category-options="categoryOptions"
      :unit-options="unitMasterOptions"
      :material-unit-options="materialUnits"
      :has-movements="materialHasMovements"
      :global-conversions="globalConversions"
      :errors="validationErrors"
      :affected-variants="affectedVariants"
      @close="formModal.close()"
      @submit="handleFormSubmit"
    />

    <!-- ========================================== -->
    <!-- VIEW DRAWER                                -->
    <!-- ========================================== -->
    <MaterialViewDrawer
      :is-open="drawer.isOpen.value"
      :material="drawer.data.value"
      :can-view-valuation="canViewValuation"
      @close="drawer.close()"
      @edit="(mat) => { drawer.close(); handleEditMaterial(mat); }"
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