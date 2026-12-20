import { computed, ref } from 'vue';
import { defineStore } from 'pinia';
import { recipeApi } from '@/features/catalog/recipes/api/recipeApi';
import { getErrorMessage } from '@shared/utils/getErrorMessage';
import type {
  RecipeRevisionDetail,
  RecipeRevisionListItem,
  RecipeRevisionPagination,
} from '@/features/catalog/recipes/types/recipe';

const emptyPagination = (): RecipeRevisionPagination => ({
  current_page: 1,
  last_page: 1,
  per_page: 15,
  total: 0,
});

/**
 * State of the read-only revision history drawer of the recipe builder.
 *
 * The list is paginated (newest first) and selecting an entry loads its
 * snapshot + diff. Tokens make sure a slow response never overwrites a newer
 * selection or a newer page.
 */
export const useRecipeRevisionStore = defineStore('recipeRevision', () => {
  // ==========================================
  // STATE
  // ==========================================
  const revisions = ref<RecipeRevisionListItem[]>([]);
  const pagination = ref<RecipeRevisionPagination>(emptyPagination());
  const isLoadingList = ref<boolean>(false);
  const listError = ref<string | null>(null);

  const selectedRevisionId = ref<number | null>(null);
  const detail = ref<RecipeRevisionDetail | null>(null);
  const isLoadingDetail = ref<boolean>(false);
  const detailError = ref<string | null>(null);

  let listToken = 0;
  let detailToken = 0;

  // ==========================================
  // DERIVED
  // ==========================================
  const hasRevisions = computed<boolean>(() => revisions.value.length > 0);

  const canGoPrevious = computed<boolean>(() => pagination.value.current_page > 1);
  const canGoNext = computed<boolean>(
    () => pagination.value.current_page < pagination.value.last_page,
  );

  // ==========================================
  // ACTIONS
  // ==========================================
  const selectRevision = async (variantId: number, revisionId: number): Promise<void> => {
    const token = ++detailToken;

    selectedRevisionId.value = revisionId;
    detail.value = null;
    detailError.value = null;
    isLoadingDetail.value = true;

    try {
      const response = await recipeApi.getVariantRevision(variantId, revisionId);
      if (token !== detailToken) return;

      detail.value = response.data.data as RecipeRevisionDetail;
    } catch (error: unknown) {
      if (token !== detailToken) return;

      detailError.value = getErrorMessage(error, 'Gagal memuat detail revisi.');
    } finally {
      if (token === detailToken) isLoadingDetail.value = false;
    }
  };

  /**
   * Load one page of the history. The newest revision of the page is opened
   * automatically when the previous selection is no longer listed.
   */
  const loadRevisions = async (variantId: number, page = 1): Promise<void> => {
    const token = ++listToken;

    isLoadingList.value = true;
    listError.value = null;

    try {
      const response = await recipeApi.getVariantRevisions(variantId, { page });
      if (token !== listToken) return;

      revisions.value = (response.data.data ?? []) as RecipeRevisionListItem[];

      const meta = response.data.meta as Partial<RecipeRevisionPagination> | undefined;
      if (meta) {
        pagination.value = {
          current_page: meta.current_page ?? page,
          last_page: meta.last_page ?? 1,
          per_page: meta.per_page ?? 15,
          total: meta.total ?? revisions.value.length,
        };
      } else {
        pagination.value = {
          ...emptyPagination(),
          current_page: page,
          total: revisions.value.length,
        };
      }

      const stillListed = revisions.value.some(
        (revision) => revision.id === selectedRevisionId.value,
      );

      if (!stillListed) {
        selectedRevisionId.value = null;
        detail.value = null;
        detailError.value = null;

        const newest = revisions.value[0];
        if (newest) void selectRevision(variantId, newest.id);
      }
    } catch (error: unknown) {
      if (token !== listToken) return;

      revisions.value = [];
      listError.value = getErrorMessage(error, 'Gagal memuat riwayat revisi.');
    } finally {
      if (token === listToken) isLoadingList.value = false;
    }
  };

  /** Drop everything, invalidating any request still in flight. */
  const reset = (): void => {
    listToken++;
    detailToken++;

    revisions.value = [];
    pagination.value = emptyPagination();
    isLoadingList.value = false;
    listError.value = null;
    selectedRevisionId.value = null;
    detail.value = null;
    isLoadingDetail.value = false;
    detailError.value = null;
  };

  return {
    // State
    revisions,
    pagination,
    isLoadingList,
    listError,
    selectedRevisionId,
    detail,
    isLoadingDetail,
    detailError,
    // Derived
    hasRevisions,
    canGoPrevious,
    canGoNext,
    // Actions
    loadRevisions,
    selectRevision,
    reset,
  };
});
