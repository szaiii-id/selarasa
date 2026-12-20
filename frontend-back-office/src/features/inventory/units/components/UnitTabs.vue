<script setup lang="ts">
import { nextTick, ref } from 'vue';
import type { UnitTabKey } from '../types/unit';

const props = defineProps<{
  modelValue: UnitTabKey;
}>();

const emit = defineEmits<{
  (e: 'update:modelValue', value: UnitTabKey): void;
}>();

const tabs: ReadonlyArray<{ key: UnitTabKey; label: string }> = [
  { key: 'units', label: 'Satuan Global' },
  { key: 'global', label: 'Konversi Global' },
  { key: 'ingredient', label: 'Konversi Per Bahan' },
];

const tabRefs = ref<HTMLButtonElement[]>([]);

const setTabRef = (element: Element | null, index: number) => {
  if (element instanceof HTMLButtonElement) tabRefs.value[index] = element;
};

const selectTab = (key: UnitTabKey) => {
  if (key !== props.modelValue) emit('update:modelValue', key);
};

/**
 * Keyboard support for the tablist: ArrowLeft/ArrowRight/Home/End.
 * Sesuai pola WAI-ARIA tabs.
 */
const handleKeydown = (event: KeyboardEvent, index: number) => {
  let nextIndex: number | null = null;

  switch (event.key) {
    case 'ArrowRight':
      nextIndex = (index + 1) % tabs.length;
      break;
    case 'ArrowLeft':
      nextIndex = (index - 1 + tabs.length) % tabs.length;
      break;
    case 'Home':
      nextIndex = 0;
      break;
    case 'End':
      nextIndex = tabs.length - 1;
      break;
    default:
      return;
  }

  event.preventDefault();
  const nextTab = tabs[nextIndex]!;
  emit('update:modelValue', nextTab.key);
  nextTick(() => tabRefs.value[nextIndex!]?.focus());
};
</script>

<template>
  <div
    class="rounded-2xl bg-white/50 border border-white/60 p-1 overflow-x-auto"
    role="tablist"
    aria-label="Satuan dan konversi"
  >
    <div class="flex gap-1 min-w-max">
      <button
        v-for="(tab, index) in tabs"
        :key="tab.key"
        :ref="(el) => setTabRef(el as Element | null, index)"
        type="button"
        role="tab"
        :id="`unit-tab-${tab.key}`"
        :aria-selected="modelValue === tab.key"
        :aria-controls="`unit-panel-${tab.key}`"
        :tabindex="modelValue === tab.key ? 0 : -1"
        class="px-4 py-2.5 rounded-xl text-xs font-bold whitespace-nowrap transition-colors outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
        :class="
          modelValue === tab.key
            ? 'bg-primary text-white shadow-sm'
            : 'text-text-secondary hover:bg-white/70 hover:text-text-primary'
        "
        @click="selectTab(tab.key)"
        @keydown="handleKeydown($event, index)"
      >
        {{ tab.label }}
      </button>
    </div>
  </div>
</template>
