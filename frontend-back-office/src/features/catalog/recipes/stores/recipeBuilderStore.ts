import { computed, ref } from 'vue';
import { defineStore } from 'pinia';
import { recipeApi } from '@/features/catalog/recipes/api/recipeApi';
import { unitApi } from '@/features/inventory/units/api/unitApi';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import { formatQtyInput, normalizeQtyInput } from '@/features/catalog/recipes/utils/qty';
import type { MaterialUnitOption } from '@/features/inventory/units/types/unit';
import type {
  RecipeDetail,
  RecipeItemPayload,
  RecipeLineDraft,
  RecipePreviewStatus,
} from '@/features/catalog/recipes/types/recipe';

type FieldErrors = Record<string, string[]>;

const fieldErrorsOf = (error: unknown): FieldErrors =>
  isApiError(error)
    ? ((error.response?.data as { errors?: FieldErrors })?.errors ?? {})
    : {};

const statusOf = (error: unknown): number | null =>
  isApiError(error) ? (error.response?.status ?? null) : null;

const CONFLICT_TEXT = 'Resep telah diubah oleh pengguna lain.';

/**
 * State of the recipe builder (BOM editor) for one variant.
 *
 * The store owns the draft lines so every mutation can invalidate the
 * debounced preview in one place: a save is only offered while the preview
 * of the current draft succeeded. Writes are optimistic-locked with the
 * `recipe_version` of the last detail the server sent.
 */
export const useRecipeBuilderStore = defineStore('recipeBuilder', () => {
  // ==========================================
  // STATE
  // ==========================================
  const detail = ref<RecipeDetail | null>(null);
  const isLoading = ref<boolean>(false);
  const loadError = ref<string | null>(null);
  const loadErrorStatus = ref<number | null>(null);

  const lines = ref<RecipeLineDraft[]>([]);
  const reason = ref<string>('');

  const preview = ref<RecipeDetail | null>(null);
  const previewStatus = ref<RecipePreviewStatus>('idle');
  const previewError = ref<string | null>(null);
  const previewErrors = ref<FieldErrors>({});
  const isPreviewing = ref<boolean>(false);

  const isSaving = ref<boolean>(false);
  const saveError = ref<string | null>(null);
  const saveErrors = ref<FieldErrors>({});

  const isCopying = ref<boolean>(false);
  const copyError = ref<string | null>(null);
  const copyErrors = ref<FieldErrors>({});

  const isClearing = ref<boolean>(false);
  const clearError = ref<string | null>(null);
  const clearErrors = ref<FieldErrors>({});

  /** Last 409 from a write; cleared by a reload or an explicit dismiss. */
  const conflictMessage = ref<string | null>(null);
  /**
   * A 409 proves the version in `detail` is stale. It stays true after the
   * banner is dismissed so no write is retried against the old version.
   */
  const versionConflict = ref<boolean>(false);
  const successMessage = ref<string | null>(null);

  const materialUnits = ref<Record<number, MaterialUnitOption[]>>({});
  const loadingUnits = ref<Record<number, boolean>>({});
  const unitErrors = ref<Record<number, string>>({});

  /** Only the newest preview response may land (debounce + slow network). */
  let previewToken = 0;
  let lineSequence = 0;

  // ==========================================
  // DERIVED
  // ==========================================
  const recipeVersion = computed<number>(() => detail.value?.recipe_version ?? 0);
  const stockMode = computed(() => detail.value?.stock_mode ?? 'recipe');
  const outletCode = computed<string | null>(() => detail.value?.outlet_code ?? null);
  const variantLabel = computed<string>(() => {
    if (!detail.value) return '';
    return `${detail.value.product_name} · ${detail.value.variant_name}`;
  });

  const summary = computed(() => preview.value?.summary ?? null);
  const previewItems = computed(() => preview.value?.items ?? []);

  const hasLines = computed<boolean>(() => lines.value.length > 0);

  const maxLines = computed<number>(() => {
    if (stockMode.value === 'none') return 0;
    if (stockMode.value === 'direct') return 1;
    return 100;
  });

  const canAddLine = computed<boolean>(
    () => maxLines.value > 0 && lines.value.length < maxLines.value,
  );

  /**
   * Backend line-count rules per stock mode (also enforced server-side):
   * none = 0, direct = exactly 1, recipe = 1..100.
   */
  const lineCountError = computed<string | null>(() => {
    if (!detail.value) return null;

    const count = lines.value.length;

    if (stockMode.value === 'none') {
      return count > 0 ? 'Produk tanpa stok tidak boleh punya baris resep.' : null;
    }
    if (stockMode.value === 'direct' && count !== 1) {
      return 'Produk stok langsung harus punya tepat satu baris.';
    }
    if (stockMode.value === 'recipe' && count < 1) {
      return 'Resep minimal punya satu baris. Kosongkan lewat tombol Kosongkan Resep.';
    }
    return null;
  });

  /** Payload lines, or null while any line is incomplete or malformed. */
  const payloadItems = computed<RecipeItemPayload[] | null>(() => {
    const items: RecipeItemPayload[] = [];

    for (const [index, line] of lines.value.entries()) {
      if (line.raw_material_id === '' || line.unit_id === '') return null;

      const netQty = normalizeQtyInput(line.net_qty);
      if (netQty === null) return null;

      items.push({
        raw_material_id: line.raw_material_id,
        unit_id: line.unit_id,
        net_qty: netQty,
        sort_order: index,
      });
    }

    return items;
  });

  const isDraftValid = computed<boolean>(
    () => payloadItems.value !== null && lineCountError.value === null,
  );

  /** Changes with every keystroke, unit pick or reorder: drives the debounce. */
  const draftSignature = computed<string>(() =>
    lines.value
      .map((line) => `${line.raw_material_id}|${line.unit_id}|${line.net_qty}`)
      .join('~'),
  );

  /**
   * Composition only, ignoring order: `sort_order` never bumps the version,
   * so a reorder alone must not enable the save button.
   */
  const compositionSignature = (items: { raw_material_id: number; unit_id: number; net_qty: string }[]): string =>
    items
      .map((item) => `${item.raw_material_id}|${item.unit_id}|${normalizeQtyInput(item.net_qty) ?? item.net_qty}`)
      .sort()
      .join('~');

  const isDirty = computed<boolean>(() => {
    if (!detail.value) return false;
    const current = lines.value
      .filter((line) => line.raw_material_id !== '' && line.unit_id !== '')
      .map((line) => ({
        raw_material_id: line.raw_material_id as number,
        unit_id: line.unit_id as number,
        net_qty: line.net_qty,
      }));

    return (
      compositionSignature(current) !==
      compositionSignature(
        detail.value.items.map((item) => ({
          raw_material_id: item.raw_material_id,
          unit_id: item.input_unit_id,
          net_qty: item.net_qty,
        })),
      )
    );
  });

  /** Save stays blocked while the preview is pending, failed or stale. */
  const canSave = computed<boolean>(
    () =>
      !!summary.value &&
      isDirty.value &&
      isDraftValid.value &&
      previewStatus.value === 'ready' &&
      !isPreviewing.value &&
      !isSaving.value &&
      !versionConflict.value,
  );

  const canClear = computed<boolean>(
    () =>
      (detail.value?.items.length ?? 0) > 0 &&
      !isClearing.value &&
      !isSaving.value &&
      !versionConflict.value,
  );
  const canCopy = computed<boolean>(
    () => !isCopying.value && !isSaving.value && !isClearing.value && !versionConflict.value,
  );

  const isPreviewWaitingForInput = computed<boolean>(
    () => previewStatus.value === 'pending' && !isPreviewing.value && !isDraftValid.value,
  );

  const unitOptionsFor = (materialId: number | ''): MaterialUnitOption[] =>
    materialId === '' ? [] : (materialUnits.value[materialId] ?? []);

  const isLoadingUnitsFor = (materialId: number | ''): boolean =>
    materialId !== '' && loadingUnits.value[materialId] === true;

  const unitErrorFor = (materialId: number | ''): string | null =>
    materialId === '' ? null : (unitErrors.value[materialId] ?? null);

  // ==========================================
  // HELPERS
  // ==========================================
  const markDraftChanged = (): void => {
    // Any in-flight preview now describes an older draft: drop its answer.
    previewToken++;
    isPreviewing.value = false;
    previewStatus.value = 'pending';
    successMessage.value = null;
  };

  const newLine = (line: Omit<RecipeLineDraft, 'key'>): RecipeLineDraft => ({
    key: `recipe-line-${++lineSequence}`,
    ...line,
  });

  const applyDetail = (next: RecipeDetail): void => {
    detail.value = next;

    lines.value = next.items.map((item) =>
      newLine({
        raw_material_id: item.raw_material_id,
        unit_id: item.input_unit_id,
        net_qty: formatQtyInput(item.net_qty),
      }),
    );

    preview.value = next;
    previewStatus.value = next.items.length > 0 ? 'ready' : 'idle';
    previewError.value = null;
    previewErrors.value = {};
    isPreviewing.value = false;
    previewToken++;
  };

  const handleWriteError = (error: unknown, fallback: string, setError: (message: string) => void): void => {
    if (statusOf(error) === 409) {
      versionConflict.value = true;
      conflictMessage.value = CONFLICT_TEXT;
      setError(`${CONFLICT_TEXT} Muat ulang versi terbaru lalu coba lagi.`);
      return;
    }
    setError(getErrorMessage(error, fallback));
  };

  // ==========================================
  // LOAD
  // ==========================================
  const loadRecipe = async (variantId: number): Promise<void> => {
    isLoading.value = true;
    loadError.value = null;
    loadErrorStatus.value = null;
    conflictMessage.value = null;
    versionConflict.value = false;
    successMessage.value = null;

    try {
      const response = await recipeApi.getVariantRecipe(variantId);
      applyDetail(response.data.data);
      reason.value = '';
    } catch (error: unknown) {
      loadError.value = getErrorMessage(error, 'Gagal memuat resep.');
      loadErrorStatus.value = statusOf(error);
    } finally {
      isLoading.value = false;
    }
  };

  // ==========================================
  // DRAFT LINES
  // ==========================================
  const addLine = (): void => {
    if (!canAddLine.value) return;
    lines.value.push(newLine({ raw_material_id: '', unit_id: '', net_qty: '' }));
    markDraftChanged();
  };

  const removeLine = (index: number): void => {
    if (index < 0 || index >= lines.value.length) return;
    lines.value.splice(index, 1);
    markDraftChanged();
  };

  /** Swap a line with its neighbour; order alone never changes the version. */
  const moveLine = (index: number, direction: -1 | 1): void => {
    const target = index + direction;
    if (index < 0 || target < 0 || target >= lines.value.length) return;

    const [line] = lines.value.splice(index, 1);
    if (line) lines.value.splice(target, 0, line);
    markDraftChanged();
  };

  const setLineQty = (index: number, value: string): void => {
    const line = lines.value[index];
    if (!line) return;
    line.net_qty = value;
    markDraftChanged();
  };

  const setLineUnit = (index: number, unitId: number | ''): void => {
    const line = lines.value[index];
    if (!line) return;
    line.unit_id = unitId;
    markDraftChanged();
  };

  const loadMaterialUnits = async (materialId: number): Promise<MaterialUnitOption[]> => {
    const cached = materialUnits.value[materialId];
    if (cached) return cached;

    loadingUnits.value = { ...loadingUnits.value, [materialId]: true };
    unitErrors.value = { ...unitErrors.value, [materialId]: '' };

    try {
      const response = await unitApi.getMaterialUnits(materialId);
      const units = (response.data.data ?? []) as MaterialUnitOption[];
      materialUnits.value = { ...materialUnits.value, [materialId]: units };
      return units;
    } catch (error: unknown) {
      unitErrors.value = {
        ...unitErrors.value,
        [materialId]: getErrorMessage(error, 'Gagal memuat satuan bahan.'),
      };
      return [];
    } finally {
      loadingUnits.value = { ...loadingUnits.value, [materialId]: false };
    }
  };

  /**
   * Pick a material: reset the unit, then preselect the material's default
   * recipe unit (or its base unit) once the valid units arrive.
   */
  const setLineMaterial = async (index: number, materialId: number | ''): Promise<void> => {
    const line = lines.value[index];
    if (!line || line.raw_material_id === materialId) return;

    line.raw_material_id = materialId;
    line.unit_id = '';
    markDraftChanged();

    if (materialId === '') return;

    const units = await loadMaterialUnits(materialId);

    // The line may have changed while the request was in flight.
    const current = lines.value[index];
    if (!current || current.raw_material_id !== materialId || current.unit_id !== '') return;

    const preferred =
      units.find((unit) => unit.is_default_recipe_unit && unit.factor_to_base !== null) ??
      units.find((unit) => unit.is_base_unit) ??
      units.find((unit) => unit.factor_to_base !== null) ??
      units[0];

    if (preferred) {
      current.unit_id = preferred.id;
      markDraftChanged();
    }
  };

  // ==========================================
  // PREVIEW (debounced by the page)
  // ==========================================
  const previewRecipe = async (variantId: number): Promise<boolean> => {
    const items = payloadItems.value;

    if (!items || lineCountError.value !== null) {
      previewStatus.value = 'pending';
      return false;
    }

    const token = ++previewToken;
    isPreviewing.value = true;
    previewError.value = null;
    previewErrors.value = {};
    previewStatus.value = 'pending';

    try {
      const response = await recipeApi.previewVariantRecipe(variantId, { items });
      if (token !== previewToken) return false;

      preview.value = response.data.data;
      previewStatus.value = 'ready';
      return true;
    } catch (error: unknown) {
      if (token !== previewToken) return false;

      previewStatus.value = 'error';
      previewError.value = getErrorMessage(error, 'Gagal menghitung HPP draf.');
      previewErrors.value = fieldErrorsOf(error);
      return false;
    } finally {
      if (token === previewToken) isPreviewing.value = false;
    }
  };

  // ==========================================
  // WRITE
  // ==========================================
  const saveRecipe = async (variantId: number): Promise<boolean> => {
    const items = payloadItems.value;
    if (!detail.value || !items || !canSave.value) return false;

    isSaving.value = true;
    saveError.value = null;
    saveErrors.value = {};
    conflictMessage.value = null;
    successMessage.value = null;

    try {
      const response = await recipeApi.saveVariantRecipe(variantId, {
        items,
        expected_version: detail.value.recipe_version,
        reason: reason.value.trim() === '' ? null : reason.value.trim(),
      });

      const changed = Boolean(response.data.changed);
      applyDetail(response.data.data);
      reason.value = '';
      successMessage.value = changed
        ? `Resep tersimpan sebagai versi ${detail.value?.recipe_version ?? ''}.`
        : 'Komposisi tidak berubah; versi resep tidak bertambah.';

      return true;
    } catch (error: unknown) {
      saveErrors.value = fieldErrorsOf(error);
      handleWriteError(error, 'Gagal menyimpan resep.', (message) => {
        saveError.value = message;
      });
      return false;
    } finally {
      isSaving.value = false;
    }
  };

  const clearRecipe = async (variantId: number, clearReason: string): Promise<boolean> => {
    if (!detail.value) return false;

    isClearing.value = true;
    clearError.value = null;
    clearErrors.value = {};
    conflictMessage.value = null;
    successMessage.value = null;

    try {
      const response = await recipeApi.clearVariantRecipe(variantId, {
        expected_version: detail.value.recipe_version,
        reason: clearReason.trim(),
      });

      applyDetail(response.data.data);
      reason.value = '';
      successMessage.value = 'Resep dikosongkan dan tercatat sebagai revisi baru.';
      return true;
    } catch (error: unknown) {
      clearErrors.value = fieldErrorsOf(error);
      handleWriteError(error, 'Gagal mengosongkan resep.', (message) => {
        clearError.value = message;
      });
      return false;
    } finally {
      isClearing.value = false;
    }
  };

  const copyRecipe = async (variantId: number, sourceVariantId: number): Promise<boolean> => {
    if (!detail.value) return false;

    isCopying.value = true;
    copyError.value = null;
    copyErrors.value = {};
    conflictMessage.value = null;
    successMessage.value = null;

    try {
      const response = await recipeApi.copyVariantRecipe(variantId, {
        source_variant_id: sourceVariantId,
        expected_version: detail.value.recipe_version,
        reason: reason.value.trim() === '' ? null : reason.value.trim(),
      });

      applyDetail(response.data.data);
      reason.value = '';
      successMessage.value = `Resep disalin dari varian sumber sebagai versi ${detail.value?.recipe_version ?? ''}.`;
      return true;
    } catch (error: unknown) {
      copyErrors.value = fieldErrorsOf(error);
      handleWriteError(error, 'Gagal menyalin resep.', (message) => {
        copyError.value = message;
      });
      return false;
    } finally {
      isCopying.value = false;
    }
  };

  // ==========================================
  // MISC
  // ==========================================
  const dismissConflict = (): void => {
    conflictMessage.value = null;
  };

  const reset = (): void => {
    previewToken++;
    detail.value = null;
    lines.value = [];
    reason.value = '';
    preview.value = null;
    previewStatus.value = 'idle';
    previewError.value = null;
    previewErrors.value = {};
    isPreviewing.value = false;
    isLoading.value = false;
    loadError.value = null;
    loadErrorStatus.value = null;
    isSaving.value = false;
    saveError.value = null;
    saveErrors.value = {};
    isCopying.value = false;
    copyError.value = null;
    copyErrors.value = {};
    isClearing.value = false;
    clearError.value = null;
    clearErrors.value = {};
    conflictMessage.value = null;
    versionConflict.value = false;
    successMessage.value = null;
    materialUnits.value = {};
    loadingUnits.value = {};
    unitErrors.value = {};
  };

  return {
    // State
    detail,
    isLoading,
    loadError,
    loadErrorStatus,
    lines,
    reason,
    preview,
    previewStatus,
    previewError,
    previewErrors,
    isPreviewing,
    isSaving,
    saveError,
    saveErrors,
    isCopying,
    copyError,
    copyErrors,
    isClearing,
    clearError,
    clearErrors,
    conflictMessage,
    versionConflict,
    successMessage,
    materialUnits,
    loadingUnits,
    unitErrors,
    // Derived
    recipeVersion,
    stockMode,
    outletCode,
    variantLabel,
    summary,
    previewItems,
    hasLines,
    maxLines,
    canAddLine,
    lineCountError,
    payloadItems,
    isDraftValid,
    draftSignature,
    isDirty,
    canSave,
    canClear,
    canCopy,
    isPreviewWaitingForInput,
    // Helpers
    unitOptionsFor,
    isLoadingUnitsFor,
    unitErrorFor,
    // Actions
    loadRecipe,
    addLine,
    removeLine,
    moveLine,
    setLineQty,
    setLineUnit,
    setLineMaterial,
    loadMaterialUnits,
    previewRecipe,
    saveRecipe,
    clearRecipe,
    copyRecipe,
    dismissConflict,
    reset,
  };
});
