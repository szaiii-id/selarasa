<script setup lang="ts">
import { computed, onMounted, watch } from 'vue';
import { storeToRefs } from 'pinia';
import { useRecipeOverviewStore } from '@/features/catalog/recipes/stores/recipeOverviewStore';
import { useCatalogSettingStore } from '@/features/catalog/recipes/stores/catalogSettingStore';
import { useProductCategoryStore } from '@/features/catalog/categories/stores/productCategoryStore';
import { useAuthStore } from '@/shared/stores/authStore';
import { useTableFilters } from '@/shared/composables/useTableFilters';
import { useModal } from '@/shared/composables/useModal';
import { formatPercentDisplay } from '@/features/catalog/recipes/utils/percent';
import type {
  CatalogSettingPayload,
  CostStatus,
  MarginStatus,
  RecipeOverviewFilterState,
  RecipeOverviewFilters,
  RecipeSummaryKey,
} from '@/features/catalog/recipes/types/recipe';
import type { StockMode } from '@/features/catalog/products/types/product';

// ==========================================
// COMPONENTS
// ==========================================
import RecipePageHeader from '@/features/catalog/recipes/components/RecipePageHeader.vue';
import RecipeSummaryCards from '@/features/catalog/recipes/components/RecipeSummaryCards.vue';
import RecipeFilterBar from '@/features/catalog/recipes/components/RecipeFilterBar.vue';
import RecipeTable from '@/features/catalog/recipes/components/RecipeTable.vue';
import RecipePagination from '@/features/catalog/recipes/components/RecipePagination.vue';
import FoodCostTargetModal from '@/features/catalog/recipes/components/FoodCostTargetModal.vue';
import SuccessModal from '@/shared/components/common/SuccessModal.vue';

// ==========================================
// STORES
// ==========================================
const authStore = useAuthStore();
const overviewStore = useRecipeOverviewStore();
const settingStore = useCatalogSettingStore();
const categoryStore = useProductCategoryStore();

const {
  rows,
  isLoading,
  errorMessage,
  pagination,
  summaryCounts,
  isSummaryLoading,
  summaryError,
} = storeToRefs(overviewStore);

const {
  setting,
  isLoading: isSettingLoading,
  isSaving: isSettingSaving,
  errorMessage: settingErrorMessage,
  validationErrors: settingValidationErrors,
} = storeToRefs(settingStore);

const { allCategories } = storeToRefs(categoryStore);

const role = computed(() => authStore.user?.role ?? '');
/** Admin and manager see HPP, price and margin; inventory never does. */
const canViewFinancials = computed(() => ['admin', 'manager'].includes(role.value));
/** The target is read by admin and manager, written by admin only. */
const canEditSetting = computed(() => role.value === 'admin');

/**
 * The setting endpoint is admin/manager only, but every admin/manager row
 * also carries the target: the header still has a value when settings fail.
 */
const targetFoodCost = computed(
  () => setting.value?.target_food_cost_percent ?? rows.value[0]?.summary?.target_food_cost_percent ?? null,
);

// ==========================================
// FILTERS (URL-synced)
// ==========================================
const loadRecipes = () => {
  const params: RecipeOverviewFilters = {
    search: filters.search || undefined,
    category_id: filters.category_id ? Number(filters.category_id) : undefined,
    stock_mode: (filters.stock_mode || undefined) as StockMode | undefined,
    is_active: filters.is_active === '' ? undefined : filters.is_active === 'true',
    has_recipe: filters.has_recipe === '' ? undefined : filters.has_recipe === 'true',
    page: filters.page,
    per_page: pagination.value.per_page,
  };

  // Financial filters are admin/manager only: inventory would receive 403.
  if (canViewFinancials.value) {
    params.cost_status = (filters.cost_status || undefined) as CostStatus | undefined;
    params.margin_status = (filters.margin_status || undefined) as MarginStatus | undefined;
  }

  overviewStore.fetchOverview(params);
};

const { filters, applyFilters, changePage } = useTableFilters<RecipeOverviewFilterState>(
  {
    search: '',
    category_id: '',
    stock_mode: '',
    is_active: '',
    has_recipe: '',
    cost_status: '',
    margin_status: '',
    page: 1,
  },
  loadRecipes,
);

watch(
  () => filters.search,
  () => applyFilters(),
);

watch(
  () => [
    filters.category_id,
    filters.stock_mode,
    filters.is_active,
    filters.has_recipe,
    filters.cost_status,
    filters.margin_status,
  ],
  () => applyFilters(),
);

// ==========================================
// SUMMARY CARDS AS FILTERS
// ==========================================
const SUMMARY_FILTERS: Record<RecipeSummaryKey, Partial<RecipeOverviewFilterState>> = {
  missing_recipe: { has_recipe: 'false' },
  incomplete_hpp: { cost_status: 'incomplete' },
  over_target: { margin_status: 'warning' },
  negative_margin: { margin_status: 'negative' },
};

const activeSummaryKeys = computed<RecipeSummaryKey[]>(() =>
  (Object.keys(SUMMARY_FILTERS) as RecipeSummaryKey[]).filter((key) =>
    Object.entries(SUMMARY_FILTERS[key]).every(
      ([field, value]) => filters[field as keyof RecipeOverviewFilterState] === value,
    ),
  ),
);

/** Clicking a counter applies its filter; clicking it again clears it. */
const applySummaryFilter = (key: RecipeSummaryKey) => {
  const isActive = activeSummaryKeys.value.includes(key);
  const mapping = SUMMARY_FILTERS[key];

  Object.entries(mapping).forEach(([field, value]) => {
    (filters as Record<string, unknown>)[field] = isActive ? '' : value;
  });

  filters.page = 1;
  applyFilters();
};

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
// FOOD COST TARGET
// ==========================================
const settingsModal = useModal();
const successModal = useModal({ title: '', message: '' });

const loadSetting = () => {
  if (!canViewFinancials.value) return;
  settingStore.fetchSetting();
};

const openSettings = () => {
  settingStore.clearErrors();
  settingsModal.open();
  // Refresh while the dialog is open; the last known value stays visible.
  loadSetting();
};

const handleSettingSubmit = async (payload: CatalogSettingPayload) => {
  const saved = await settingStore.saveSetting(payload);
  if (!saved) return;

  settingsModal.close();
  successModal.open({
    title: 'Target diperbarui',
    message: `Target food cost kini ${formatPercentDisplay(payload.target_food_cost_percent)}. Status margin dihitung ulang dengan target ini.`,
  });

  loadRecipes();
  overviewStore.fetchSummary();
};

// ==========================================
// LIFECYCLE
// ==========================================
onMounted(() => {
  loadRecipes();
  categoryStore.fetchAllCategories();

  if (canViewFinancials.value) {
    loadSetting();
    overviewStore.fetchSummary();
  } else {
    overviewStore.clearSummary();
  }
});
</script>

<template>
  <div class="flex flex-col gap-6 pb-12">

    <RecipePageHeader
      :target-food-cost="targetFoodCost"
      :can-manage-setting="canViewFinancials"
      :can-edit-setting="canEditSetting"
      @open-settings="openSettings"
    />

    <!-- Read-only notice (inventory) -->
    <div
      v-if="!canViewFinancials"
      class="p-4 rounded-2xl bg-info/5 border border-info/20 text-xs text-info flex gap-3"
    >
      <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
      </svg>
      <div>
        <strong class="block mb-0.5">Akses inventory bersifat baca saja.</strong>
        Anda dapat melihat komposisi resep, tetapi HPP, harga, margin, dan target food cost
        hanya tersedia untuk admin dan manager.
      </div>
    </div>

    <RecipeSummaryCards
      v-if="canViewFinancials"
      :counts="summaryCounts"
      :is-loading="isSummaryLoading"
      :error-message="summaryError"
      :active-keys="activeSummaryKeys"
      @filter="applySummaryFilter"
      @retry="overviewStore.fetchSummary"
    />

    <RecipeFilterBar
      v-model:search="filters.search"
      v-model:category-id="filters.category_id"
      v-model:stock-mode="filters.stock_mode"
      v-model:is-active="filters.is_active"
      v-model:has-recipe="filters.has_recipe"
      v-model:cost-status="filters.cost_status"
      v-model:margin-status="filters.margin_status"
      :category-options="allCategories"
      :can-view-financials="canViewFinancials"
    />

    <div class="bg-surface/40 backdrop-blur-xl border border-white/60 rounded-3xl shadow-sm flex flex-col relative min-h-[300px] overflow-hidden">
      <RecipeTable
        :rows="rows"
        :is-loading="isLoading"
        :error-message="errorMessage"
        :can-view-financials="canViewFinancials"
        @retry="loadRecipes"
      />

      <RecipePagination
        :current-page="pagination.current_page"
        :last-page="pagination.last_page"
        :total="pagination.total"
        @prev="prevPage"
        @next="nextPage"
      />
    </div>

    <FoodCostTargetModal
      :is-open="settingsModal.isOpen.value"
      :is-loading="isSettingLoading"
      :is-saving="isSettingSaving"
      :setting="setting"
      :can-edit="canEditSetting"
      :errors="settingValidationErrors"
      :general-error="settingErrorMessage"
      @close="settingsModal.close()"
      @submit="handleSettingSubmit"
    />

    <SuccessModal
      :is-open="successModal.isOpen.value"
      :title="successModal.data.value?.title || ''"
      :message="successModal.data.value?.message || ''"
      @close="successModal.close()"
    />
  </div>
</template>
