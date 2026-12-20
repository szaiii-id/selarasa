<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useAuthStore } from '@/shared/stores/authStore';
import { useModal } from '@/shared/composables/useModal';
import { useMaterialOptions } from '@/features/inventory/materials/composables/useMaterialOptions';
import { useRecipeBuilderStore } from '@/features/catalog/recipes/stores/recipeBuilderStore';
import type { RecipeMaterialOption } from '@/features/catalog/recipes/types/recipe';

// ==========================================
// COMPONENTS
// ==========================================
import RecipeBuilderHeader from '@/features/catalog/recipes/components/RecipeBuilderHeader.vue';
import RecipeLinesEditor from '@/features/catalog/recipes/components/RecipeLinesEditor.vue';
import RecipeCostPanel from '@/features/catalog/recipes/components/RecipeCostPanel.vue';
import RecipeReadonlyLines from '@/features/catalog/recipes/components/RecipeReadonlyLines.vue';
import RecipeCopyDialog from '@/features/catalog/recipes/components/RecipeCopyDialog.vue';
import RecipeClearDialog from '@/features/catalog/recipes/components/RecipeClearDialog.vue';
import RecipeRevisionDrawer from '@/features/catalog/recipes/components/RecipeRevisionDrawer.vue';

const route = useRoute();
const authStore = useAuthStore();
const store = useRecipeBuilderStore();

const variantId = computed(() => Number(route.params.variantId ?? ''));
const isValidVariantId = computed(
  () => Number.isInteger(variantId.value) && variantId.value > 0,
);

const role = computed(() => authStore.user?.role ?? '');
/** Admin and manager may preview and write; inventory reads the composition. */
const canManage = computed(() => ['admin', 'manager'].includes(role.value));
const canViewFinancials = canManage;

// ==========================================
// MATERIAL OPTIONS
// ==========================================
const {
  options: materialOptionsRaw,
  load: loadMaterialOptions,
} = useMaterialOptions();

/**
 * Existing lines may reference a material outside the first page of options;
 * they are re-added so a saved recipe never renders an empty dropdown.
 */
const materialOptions = computed<RecipeMaterialOption[]>(() => {
  const known = new Set(materialOptionsRaw.value.map((option) => option.value));
  const extras = (store.detail?.items ?? [])
    .filter((item) => !known.has(item.raw_material_id))
    .map((item) => ({
      value: item.raw_material_id,
      label: item.raw_material_name,
      sku: item.raw_material_sku,
    }));

  return [...materialOptionsRaw.value, ...extras];
});

// ==========================================
// DEBOUNCED PREVIEW (300 ms)
// ==========================================
let previewTimer: ReturnType<typeof setTimeout> | null = null;

const cancelPreview = (): void => {
  if (previewTimer) {
    clearTimeout(previewTimer);
    previewTimer = null;
  }
};

const schedulePreview = (): void => {
  cancelPreview();
  previewTimer = setTimeout(() => {
    previewTimer = null;
    if (canManage.value && isValidVariantId.value) {
      void store.previewRecipe(variantId.value);
    }
  }, 300);
};

watch(
  () => store.draftSignature,
  () => {
    if (!canManage.value || !store.detail) return;
    // Only a draft edit (which marks the preview pending) schedules a request;
    // a freshly loaded recipe is already previewed by its detail.
    if (store.previewStatus !== 'pending') return;
    schedulePreview();
  },
);

// ==========================================
// DIALOGS
// ==========================================
const copyModal = useModal();
const clearModal = useModal();
const revisionModal = useModal();

const openCopy = (): void => {
  store.copyError = null;
  store.copyErrors = {};
  copyModal.open();
};

const openClear = (): void => {
  store.clearError = null;
  store.clearErrors = {};
  clearModal.open();
};

// ==========================================
// HANDLERS
// ==========================================
const handleReason = (value: string): void => {
  store.reason = value;
};

const handleSave = async (): Promise<void> => {
  if (!isValidVariantId.value) return;
  await store.saveRecipe(variantId.value);
};

const handleRetryPreview = (): void => {
  if (!isValidVariantId.value) return;
  void store.previewRecipe(variantId.value);
};

const handleCopy = async (sourceVariantId: number): Promise<void> => {
  if (!isValidVariantId.value) return;
  const copied = await store.copyRecipe(variantId.value, sourceVariantId);
  if (copied) copyModal.close();
};

const handleClear = async (clearReason: string): Promise<void> => {
  if (!isValidVariantId.value) return;
  const cleared = await store.clearRecipe(variantId.value, clearReason);
  if (cleared) clearModal.close();
};

/** Last-resort reload after a 409: replaces the draft with the server version. */
const handleReload = async (): Promise<void> => {
  if (!isValidVariantId.value) return;
  cancelPreview();
  await store.loadRecipe(variantId.value);
};

const handleRetryLoad = (): void => {
  if (isValidVariantId.value) void store.loadRecipe(variantId.value);
};

// ==========================================
// LIFECYCLE
// ==========================================
onMounted(() => {
  store.reset();

  if (isValidVariantId.value) {
    void store.loadRecipe(variantId.value);
  }

  if (canManage.value) {
    void loadMaterialOptions();
  }
});

watch(variantId, (id) => {
  cancelPreview();
  store.reset();

  if (Number.isInteger(id) && id > 0) {
    void store.loadRecipe(id);
  }
});

onBeforeUnmount(cancelPreview);
</script>

<template>
  <div class="flex flex-col gap-6 pb-12">
    <!-- Back -->
    <RouterLink
      to="/catalog/recipes"
      class="inline-flex items-center gap-1.5 text-xs font-semibold text-text-secondary hover:text-primary transition-colors w-fit rounded focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
    >
      <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7" />
      </svg>
      Kembali ke Resep &amp; HPP
    </RouterLink>

    <!-- Invalid route id -->
    <section
      v-if="!isValidVariantId"
      class="bg-surface/40 backdrop-blur-xl border border-white/60 rounded-3xl shadow-sm p-8 text-center"
    >
      <p class="text-sm font-bold">Varian tidak ditemukan</p>
      <p class="text-xs text-text-secondary mt-1">
        Alamat halaman tidak memuat ID varian yang valid.
      </p>
    </section>

    <!-- Loading -->
    <section
      v-else-if="store.isLoading && !store.detail"
      class="bg-surface/40 backdrop-blur-xl border border-white/60 rounded-3xl shadow-sm p-12 text-center"
      role="status"
    >
      <div
        class="inline-block w-8 h-8 rounded-full border-2 border-primary border-t-transparent animate-spin"
        aria-hidden="true"
      ></div>
      <p class="text-xs text-text-secondary mt-3">Memuat resep varian…</p>
    </section>

    <!-- Load error -->
    <section
      v-else-if="store.loadError"
      class="bg-surface/40 backdrop-blur-xl border border-white/60 rounded-3xl shadow-sm p-8 text-center"
      role="alert"
    >
      <div class="inline-flex items-center justify-center w-14 h-14 rounded-2xl bg-error/10 text-error mb-3">
        <svg class="w-7 h-7" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
        </svg>
      </div>
      <p class="text-sm font-semibold text-error">{{ store.loadError }}</p>
      <button
        type="button"
        @click="handleRetryLoad"
        class="mt-4 px-4 py-2 rounded-xl bg-primary text-white text-xs font-bold hover:opacity-90 transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
      >
        Coba lagi
      </button>
    </section>

    <!-- Loaded -->
    <template v-else-if="store.detail">
      <RecipeBuilderHeader
        :detail="store.detail"
        :can-manage="canManage"
        @open-history="revisionModal.open()"
      />

      <!-- 409 conflict from any write -->
      <div
        v-if="store.conflictMessage"
        role="alert"
        class="rounded-2xl border border-warning/30 bg-warning/10 p-4 text-warning flex flex-col sm:flex-row sm:items-center gap-3 justify-between"
      >
        <div class="text-xs">
          <strong class="block text-sm font-bold">Resep telah diubah oleh pengguna lain</strong>
          <span class="block mt-0.5">
            Muat ulang versi terbaru untuk melanjutkan. Perubahan yang belum disimpan akan hilang.
          </span>
        </div>
        <div class="flex gap-2 shrink-0">
          <button
            type="button"
            @click="handleReload"
            class="px-3.5 py-2 rounded-xl bg-warning text-white text-xs font-bold hover:opacity-90 transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-warning/40"
          >
            Muat Ulang Versi Terbaru
          </button>
          <button
            type="button"
            @click="store.dismissConflict"
            class="px-3.5 py-2 rounded-xl border border-warning/30 text-xs font-bold hover:bg-warning/10 transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-warning/40"
          >
            Tutup
          </button>
        </div>
      </div>

      <!-- Product without stock tracking -->
      <div
        v-if="store.stockMode === 'none'"
        class="rounded-2xl border border-info/20 bg-info/5 p-4 text-xs text-info flex gap-3"
      >
        <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
        </svg>
        <div>
          <strong class="block mb-0.5">Produk ini tidak melacak stok.</strong>
          Resep bahan tidak berlaku untuk produk dengan mode stok “Tanpa stok”.
        </div>
      </div>

      <!-- Read-only composition (inventory) -->
      <RecipeReadonlyLines
        v-else-if="!canViewFinancials"
        :items="store.detail.items"
      />

      <!-- Editable builder (admin / manager) -->
      <div
        v-else
        class="grid grid-cols-1 xl:grid-cols-[minmax(0,1fr)_360px] gap-6 items-start"
      >
        <RecipeLinesEditor
          :lines="store.lines"
          :preview-items="store.previewItems"
          :material-options="materialOptions"
          :units-by-material="store.materialUnits"
          :loading-units="store.loadingUnits"
          :unit-errors="store.unitErrors"
          :max-lines="store.maxLines"
          :can-add="store.canAddLine"
          :line-count-error="store.lineCountError"
          :errors="{ ...store.previewErrors, ...store.saveErrors }"
          @add="store.addLine"
          @update-material="store.setLineMaterial"
          @update-unit="store.setLineUnit"
          @update-qty="store.setLineQty"
          @remove="store.removeLine"
          @move-up="store.moveLine($event, -1)"
          @move-down="store.moveLine($event, 1)"
        />

        <div class="xl:sticky xl:top-6 flex flex-col gap-4">
          <RecipeCostPanel
            :summary="store.summary"
            :preview-status="store.previewStatus"
            :preview-error="store.previewError"
            :is-previewing="store.isPreviewing"
            :is-preview-waiting-for-input="store.isPreviewWaitingForInput"
            :can-save="store.canSave"
            :is-saving="store.isSaving"
            :save-error="store.saveError"
            :save-errors="store.saveErrors"
            :reason="store.reason"
            :can-copy="store.canCopy"
            :can-clear="store.canClear"
            :success-message="store.successMessage"
            :has-lines="store.hasLines"
            :is-dirty="store.isDirty"
            :has-version-conflict="store.versionConflict"
            @update:reason="handleReason"
            @save="handleSave"
            @copy="openCopy"
            @clear="openClear"
            @retry-preview="handleRetryPreview"
          />
        </div>
      </div>

      <!-- Dialogs -->
      <template v-if="canManage">
        <RecipeCopyDialog
          :is-open="copyModal.isOpen.value"
          :current-variant-id="store.detail.variant_id"
          :target-stock-mode="store.stockMode"
          :is-copying="store.isCopying"
          :error-message="store.copyError"
          :validation-errors="store.copyErrors"
          @close="copyModal.close()"
          @copy="handleCopy"
        />

        <RecipeClearDialog
          :is-open="clearModal.isOpen.value"
          :is-clearing="store.isClearing"
          :item-count="store.detail.items.length"
          :variant-label="store.variantLabel"
          :error-message="store.clearError"
          :validation-errors="store.clearErrors"
          @close="clearModal.close()"
          @clear="handleClear"
        />
      </template>
    </template>

    <!-- Revision history: read-only for every role, rupiah-free snapshot -->
    <RecipeRevisionDrawer
      :is-open="revisionModal.isOpen.value"
      :variant-id="isValidVariantId ? variantId : 0"
      :variant-label="store.variantLabel"
      @close="revisionModal.close()"
    />
  </div>
</template>
