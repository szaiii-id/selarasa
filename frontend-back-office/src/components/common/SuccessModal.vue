<script setup lang="ts">
import { nextTick, onBeforeUnmount, ref, useId, watch } from 'vue';

const props = defineProps<{
  isOpen: boolean;
  title: string;
  message: string;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
}>();

const titleId = useId();
const dialogPanel = ref<HTMLElement | null>(null);
let previousActiveElement: HTMLElement | null = null;

const getFocusable = () => {
  if (!dialogPanel.value) return [] as HTMLElement[];
  return Array.from(
    dialogPanel.value.querySelectorAll<HTMLElement>(
      'button:not([disabled]), [href], input, select, textarea, [tabindex]:not([tabindex="-1"])',
    ),
  ).filter((el) => !el.hasAttribute('disabled'));
};

const focusFirst = async () => {
  await nextTick();
  const focusables = getFocusable();
  (focusables[0] ?? dialogPanel.value)?.focus();
};

const restoreFocus = () => {
  const target = previousActiveElement;
  previousActiveElement = null;
  if (target && typeof target.focus === 'function') {
    target.focus();
  }
};

const handleKeydown = (event: KeyboardEvent) => {
  if (!props.isOpen) return;
  if (event.key === 'Escape') {
    event.preventDefault();
    emit('close');
  }
};

const trapFocus = (event: KeyboardEvent) => {
  if (event.key !== 'Tab') return;
  const focusables = getFocusable();
  if (focusables.length === 0) {
    event.preventDefault();
    dialogPanel.value?.focus();
    return;
  }

  const first = focusables[0]!;
  const last = focusables[focusables.length - 1]!;
  const active = document.activeElement as HTMLElement | null;

  if (event.shiftKey) {
    if (active === first || !dialogPanel.value?.contains(active)) {
      event.preventDefault();
      last.focus();
    }
    return;
  }

  if (active === last) {
    event.preventDefault();
    first.focus();
  }
};

watch(
  () => props.isOpen,
  async (isOpen) => {
    if (isOpen) {
      previousActiveElement =
        document.activeElement instanceof HTMLElement ? document.activeElement : null;
      document.addEventListener('keydown', handleKeydown);
      await focusFirst();
      return;
    }

    document.removeEventListener('keydown', handleKeydown);
    restoreFocus();
  },
  { immediate: true },
);

onBeforeUnmount(() => {
  document.removeEventListener('keydown', handleKeydown);
});
</script>

<template>
  <Transition name="modal">
    <div 
      v-if="isOpen" 
      class="fixed inset-0 z-[60] flex items-center justify-center p-4 bg-text-primary/40 backdrop-blur-sm"
      @mousedown.self="emit('close')"
    >
      <div
        ref="dialogPanel"
        role="dialog"
        aria-modal="true"
        :aria-labelledby="titleId"
        tabindex="-1"
        @keydown="trapFocus"
        class="bg-surface w-full max-w-sm rounded-[2rem] shadow-2xl overflow-hidden flex flex-col p-6 items-center text-center outline-none"
      >
        
        <!-- Success Icon -->
        <div class="w-20 h-20 bg-success/10 rounded-full flex items-center justify-center mb-5 border-4 border-success/20">
          <svg class="w-10 h-10 text-success" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7" />
          </svg>
        </div>

        <!-- Text Content -->
        <h3 :id="titleId" class="text-2xl font-bold text-text-primary mb-2">
          {{ title }}
        </h3>
        <p class="text-text-secondary text-sm font-medium mb-6 leading-relaxed">
          {{ message }}
        </p>

        <!-- Button -->
        <button 
          @click="emit('close')"
          class="w-full py-3 px-6 text-sm font-semibold text-white bg-primary hover:bg-primary/90 rounded-xl transition-[background-color,box-shadow,opacity] duration-200 shadow-md shadow-primary/20"
        >
          Got it, thanks!
        </button>

      </div>
    </div>
  </Transition>
</template>

<style scoped>
.modal-enter-active,
.modal-leave-active {
  transition: opacity 0.3s ease, transform 0.3s ease;
}

.modal-enter-from,
.modal-leave-to {
  opacity: 0;
}

.modal-enter-from .bg-surface,
.modal-leave-to .bg-surface {
  transform: scale(0.9) translateY(10px);
}
</style>
