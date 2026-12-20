import { defineStore } from 'pinia';
import { ref } from 'vue';
import { recipeApi } from '@/features/catalog/recipes/api/recipeApi';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import type {
  RecipeOverviewFilters,
  RecipeOverviewPagination,
  RecipeOverviewRow,
  RecipeSummaryCounts,
  RecipeSummaryKey,
} from '@/features/catalog/recipes/types/recipe';

/**
 * Count queries behind the attention cards. Each one asks for a single row
 * and only reads `meta.total`, so the count covers the whole catalogue
 * instead of the visible page.
 */
const SUMMARY_QUERIES: Record<RecipeSummaryKey, RecipeOverviewFilters> = {
  missing_recipe: { has_recipe: false, per_page: 1 },
  incomplete_hpp: { cost_status: 'incomplete', per_page: 1 },
  over_target: { margin_status: 'warning', per_page: 1 },
  negative_margin: { margin_status: 'negative', per_page: 1 },
};

const emptySummary = (): RecipeSummaryCounts => ({
  missing_recipe: null,
  incomplete_hpp: null,
  over_target: null,
  negative_margin: null,
});

export const useRecipeOverviewStore = defineStore('recipeOverview', () => {
  // ==========================================
  // STATE
  // ==========================================
  const rows = ref<RecipeOverviewRow[]>([]);
  const isLoading = ref<boolean>(false);
  const errorMessage = ref<string | null>(null);
  const errorStatus = ref<number | null>(null);

  const pagination = ref<RecipeOverviewPagination>({
    current_page: 1,
    last_page: 1,
    per_page: 15,
    total: 0,
  });

  const summaryCounts = ref<RecipeSummaryCounts>(emptySummary());
  const isSummaryLoading = ref<boolean>(false);
  const summaryError = ref<string | null>(null);

  // ==========================================
  // HELPERS
  // ==========================================
  const clearErrors = (): void => {
    errorMessage.value = null;
    errorStatus.value = null;
  };

  const handleError = (error: unknown, fallback: string): void => {
    errorStatus.value = isApiError(error) ? (error.response?.status ?? null) : null;
    errorMessage.value = getErrorMessage(error, fallback);
  };

  // ==========================================
  // READ
  // ==========================================
  const fetchOverview = async (filters: RecipeOverviewFilters = {}): Promise<void> => {
    isLoading.value = true;
    clearErrors();

    try {
      const response = await recipeApi.getOverview(filters);

      rows.value = response.data.data;

      if (response.data.meta) {
        pagination.value = {
          current_page: response.data.meta.current_page,
          last_page: response.data.meta.last_page,
          per_page: response.data.meta.per_page,
          total: response.data.meta.total,
        };
      }
    } catch (error: unknown) {
      handleError(error, 'Gagal memuat ringkasan resep.');
    } finally {
      isLoading.value = false;
    }
  };

  /**
   * Fill the four attention counters. Admin / manager only: the backend
   * rejects the financial filters for inventory. Partial failures keep the
   * counts that did load and surface a retry hint for the rest.
   */
  const fetchSummary = async (): Promise<void> => {
    isSummaryLoading.value = true;
    summaryError.value = null;

    const keys = Object.keys(SUMMARY_QUERIES) as RecipeSummaryKey[];
    const results = await Promise.allSettled(
      keys.map((key) => recipeApi.getOverview(SUMMARY_QUERIES[key])),
    );

    const next = { ...summaryCounts.value };
    let failed = false;

    results.forEach((result, index) => {
      const key = keys[index]!;

      if (result.status === 'fulfilled') {
        next[key] = Number(result.value.data.meta?.total ?? 0);
      } else {
        next[key] = null;
        failed = true;
      }
    });

    summaryCounts.value = next;
    summaryError.value = failed ? 'Sebagian ringkasan biaya gagal dimuat.' : null;
    isSummaryLoading.value = false;
  };

  const clearSummary = (): void => {
    summaryCounts.value = emptySummary();
    summaryError.value = null;
  };

  return {
    // State
    rows,
    isLoading,
    errorMessage,
    errorStatus,
    pagination,
    summaryCounts,
    isSummaryLoading,
    summaryError,
    // Actions
    clearErrors,
    fetchOverview,
    fetchSummary,
    clearSummary,
  };
});
