<script setup lang="ts">
import type { RawMaterial } from '@/features/inventory/types/inventory';
import type { MaterialOption } from '@/features/inventory/materials/composables/useMaterialOptions';

defineProps<{
  modelValue: number | '';
  materialOptions: MaterialOption[];
  selectedMaterial: RawMaterial | null;
  errors: Record<string, string[]>;
}>();

const emit = defineEmits<{
  (e: 'update:modelValue', value: number | ''): void;
}>();

const onChange = (event: Event) => {
  const target = event.target as HTMLSelectElement;
  const raw = target.value;
  if (raw === '') {
    emit('update:modelValue', '');
    return;
  }

  const numeric = Number(raw);
  emit('update:modelValue', Number.isNaN(numeric) ? '' : numeric);
};
</script>

<template>
  <div>
    <label class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
      Raw Material <span class="text-error">*</span>
    </label>
    <div class="relative">
      <select
        :value="modelValue"
        @change="onChange"
        class="w-full pl-4 pr-10 py-3 rounded-xl bg-gray-50 border text-sm font-medium outline-none focus-visible:ring-2 focus-visible:ring-primary/30 appearance-none cursor-pointer"
        :class="errors.raw_material_id ? 'border-error' : 'border-gray-200'"
      >
        <option value="" disabled>-- Select Material --</option>
        <option
          v-for="opt in materialOptions"
          :key="opt.value"
          :value="opt.value"
        >
          {{ opt.label }} — {{ opt.sku }}
          <template v-if="opt.isLowStock"> (Low Stock)</template>
        </option>
      </select>
      <svg
        class="absolute right-3 top-1/2 -translate-y-1/2 w-3.5 h-3.5 text-text-disabled pointer-events-none"
        fill="none"
        stroke="currentColor"
        stroke-width="2.5"
        viewBox="0 0 24 24"
      >
        <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
      </svg>
    </div>
    <p v-if="errors.raw_material_id" class="mt-1.5 text-[10px] text-error font-medium">
      {{ errors.raw_material_id[0] }}
    </p>

    <!-- Current stock hint -->
    <p v-if="selectedMaterial" class="mt-1.5 text-[10px] text-text-secondary">
      Current stock:
      <span class="font-mono font-bold text-text-primary">
        {{ Number(selectedMaterial.current_stock).toFixed(2) }} {{ selectedMaterial.unit }}
      </span>
      ·
      Minimum:
      <span class="font-mono">
        {{ Number(selectedMaterial.minimum_stock).toFixed(2) }} {{ selectedMaterial.unit }}
      </span>
    </p>
  </div>
</template>
