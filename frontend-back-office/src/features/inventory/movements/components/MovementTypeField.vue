<script setup lang="ts">
import { computed, useId } from 'vue';
import type { MovementType } from '@/features/inventory/types/inventory';
import {
  MOVEMENT_CATEGORY_OPTIONS,
  MOVEMENT_TYPE_META,
  categoryOfType,
} from '../utils/movementTypeMeta';

const props = defineProps<{
  movementType: '' | MovementType;
  errors: Record<string, string[]>;
}>();

const emit = defineEmits<{
  (e: 'update:movementType', value: MovementType): void;
}>();

const selectId = useId();
const hintId = useId();

const activeCategory = computed(() =>
  props.movementType === '' ? null : categoryOfType(props.movementType),
);

const subOptions = computed(() =>
  activeCategory.value
    ? activeCategory.value.types.map((type) => MOVEMENT_TYPE_META[type])
    : [],
);

const activeMeta = computed(() =>
  props.movementType === '' ? null : MOVEMENT_TYPE_META[props.movementType],
);

const selectCategory = (key: 'in' | 'out' | 'adjust') => {
  const category = MOVEMENT_CATEGORY_OPTIONS.find((option) => option.key === key);
  if (!category) return;

  if (props.movementType !== '' && category.types.includes(props.movementType)) {
    return; // already in this category
  }

  emit('update:movementType', category.types[0]!);
};

const onSelectType = (event: Event) => {
  emit('update:movementType', (event.target as HTMLSelectElement).value as MovementType);
};
</script>

<template>
  <fieldset>
    <legend class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
      Tipe Movement <span class="text-error" aria-hidden="true">*</span>
    </legend>

    <div class="grid grid-cols-3 gap-2 p-1.5 rounded-xl bg-gray-100">
      <button
        v-for="category in MOVEMENT_CATEGORY_OPTIONS"
        :key="category.key"
        type="button"
        :aria-pressed="activeCategory?.key === category.key"
        @click="selectCategory(category.key)"
        class="px-3 py-2.5 rounded-lg text-sm font-bold transition flex items-center justify-center gap-2 outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
        :class="
          activeCategory?.key === category.key
            ? `${category.bg} text-white shadow`
            : 'text-text-secondary hover:bg-white/60'
        "
      >
        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" :d="category.arrow" />
        </svg>
        {{ category.label }}
      </button>
    </div>

    <!-- Jenis spesifik dalam kategori terpilih -->
    <div v-if="subOptions.length > 1" class="mt-3">
      <label :for="selectId" class="block text-[10px] font-semibold text-text-secondary mb-1.5">
        Jenis
      </label>
      <select
        :id="selectId"
        :value="movementType"
        @change="onSelectType"
        class="w-full px-4 py-2.5 rounded-xl bg-gray-50 border border-gray-200 text-sm font-medium outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
      >
        <option v-for="option in subOptions" :key="option.type" :value="option.type">
          {{ option.title }}
        </option>
      </select>
    </div>

    <p v-if="activeMeta" :id="hintId" class="mt-2 text-[10px] text-text-secondary">
      {{ activeMeta.description }}
    </p>

    <p v-if="errors.movement_type" class="mt-1.5 text-[10px] text-error font-medium">
      {{ errors.movement_type[0] }}
    </p>
  </fieldset>
</template>
