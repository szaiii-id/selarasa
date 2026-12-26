<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useModifierSimulationStore } from '../stores/modifierSimulationStore';
import type { ModifierLookupMaterial } from '../types/modifier';

const props = withDefaults(
  defineProps<{
    modelValue: number | '';
    comboLabel: string;
    disabled?: boolean;
    excludedIds?: number[];
  }>(),
  { disabled: false, excludedIds: () => [] },
);

const emit = defineEmits<{
  (e: 'update:modelValue', value: number | ''): void;
}>();

const store = useModifierSimulationStore();
const open = ref(false);
const query = ref('');
let debounceTimer: ReturnType<typeof setTimeout> | null = null;
let blurTimer: ReturnType<typeof setTimeout> | null = null;

const selectedMaterial = computed(() =>
  props.modelValue === ''
    ? null
    : store.materials.find((material) => material.id === props.modelValue) ?? null,
);

const formatMaterial = (material: ModifierLookupMaterial): string => {
  const unit = material.base_unit?.code;
  return `${material.sku} — ${material.name}${unit ? ` (${unit})` : ''}`;
};

const selectedLabel = computed(() =>
  selectedMaterial.value
    ? formatMaterial(selectedMaterial.value)
    : props.modelValue === ''
      ? ''
      : `#${props.modelValue}`,
);

const inputValue = computed(() => (open.value && query.value !== '' ? query.value : selectedLabel.value));

const results = computed(() =>
  store.materialSearchResults.filter((material) => !props.excludedIds.includes(material.id)),
);

watch(
  () => props.modelValue,
  (value) => {
    if (value !== '') void store.resolveMaterials([Number(value)]);
  },
  { immediate: true },
);

const scheduleSearch = (): void => {
  if (debounceTimer !== null) clearTimeout(debounceTimer);
  debounceTimer = setTimeout(() => {
    void store.searchMaterials(query.value, 1, false);
  }, 280);
};

const onFocus = (): void => {
  if (props.disabled) return;
  if (blurTimer !== null) clearTimeout(blurTimer);
  open.value = true;
  if (store.materialSearchResults.length === 0) {
    void store.searchMaterials('', 1, false);
  }
};

const onInput = (event: Event): void => {
  query.value = (event.target as HTMLInputElement).value;
  open.value = true;
  scheduleSearch();
};

const select = (material: ModifierLookupMaterial): void => {
  emit('update:modelValue', material.id);
  query.value = '';
  open.value = false;
};

const onBlur = (): void => {
  blurTimer = setTimeout(() => {
    open.value = false;
    query.value = '';
  }, 150);
};

const retry = (): void => {
  void store.searchMaterials(query.value, 1, false);
};

onBeforeUnmount(() => {
  if (debounceTimer !== null) clearTimeout(debounceTimer);
  if (blurTimer !== null) clearTimeout(blurTimer);
});
</script>

<template>
  <div class="relative">
    <input
      :value="inputValue"
      type="text"
      role="combobox"
      :aria-label="comboLabel"
      :aria-expanded="open"
      :disabled="disabled"
      autocomplete="off"
      :placeholder="selectedLabel || 'Cari kode atau nama bahan...'"
      class="mt-1 w-full rounded-lg border bg-white/70 px-3 py-2 text-sm font-normal outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
      :class="disabled ? 'border-white/70 opacity-60' : 'border-white/70'"
      @focus="onFocus"
      @input="onInput"
      @blur="onBlur"
      @keydown.esc="open = false"
    />
    <div
      v-if="open"
      role="listbox"
      :aria-label="`${comboLabel} options`"
      class="absolute z-30 mt-1 max-h-64 w-full overflow-y-auto rounded-xl border border-custom-border bg-surface p-1 shadow-xl"
    >
      <p v-if="store.materialSearchLoading && results.length === 0" class="px-2 py-2 text-[11px] text-text-secondary">
        Memuat bahan...
      </p>
      <div v-else-if="store.materialSearchError" class="space-y-1 px-2 py-2 text-[11px] text-error">
        <p>{{ store.materialSearchError }}</p>
        <button type="button" class="rounded border border-error/30 px-2 py-0.5 font-semibold" @mousedown.prevent="retry">
          Coba lagi
        </button>
      </div>
      <p v-else-if="results.length === 0" class="px-2 py-2 text-[11px] text-text-secondary">
        Bahan tidak ditemukan.
      </p>
      <button
        v-for="material in results"
        :key="material.id"
        type="button"
        role="option"
        :aria-selected="material.id === modelValue"
        class="flex w-full items-center gap-2 rounded-lg px-2 py-1.5 text-left text-[11px] hover:bg-primary/10"
        :class="material.id === modelValue ? 'bg-primary/10 font-semibold' : ''"
        @mousedown.prevent="select(material)"
      >
        <span class="flex-1">{{ formatMaterial(material) }}</span>
        <span
          v-if="!material.is_active"
          class="rounded bg-text-disabled/10 px-1.5 text-[9px] font-bold text-text-secondary"
        >
          Nonaktif
        </span>
        <span
          v-if="material.is_deleted"
          class="rounded bg-error/10 px-1.5 text-[9px] font-bold text-error"
        >
          Terhapus
        </span>
      </button>
      <button
        v-if="store.materialHasMore && !store.materialSearchLoading"
        type="button"
        class="mt-1 w-full rounded-lg border border-dashed border-custom-border px-2 py-1.5 text-[11px] font-semibold hover:bg-white/60"
        @mousedown.prevent="store.loadMoreMaterials()"
      >
        Load more
      </button>
      <p v-else-if="store.materialSearchLoading && results.length > 0" class="px-2 py-1 text-[10px] text-text-secondary">
        Memuat lagi...
      </p>
    </div>
  </div>
</template>
