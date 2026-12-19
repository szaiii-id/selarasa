<script setup lang="ts">
import { ref, useId, watch } from 'vue';
import { useModalFocus } from '@shared/composables/useModalFocus';

const props = withDefaults(defineProps<{
  isOpen: boolean;
  title?: string;
  message?: string;
  pinCode?: string | null;
  username?: string | null;
  closeText?: string;
}>(), {
  title: 'Success!',
  message: 'Action completed successfully.',
  pinCode: null,
  username: null,
  closeText: 'Got it, thanks!',
});

const emit = defineEmits<{
  (e: 'close'): void;
}>();

const titleId = useId();
const dialogPanel = ref<HTMLElement | null>(null);

useModalFocus(dialogPanel, () => props.isOpen, {
  canClose: () => !props.pinCode,
  onClose: () => emit('close'),
});

const isCopied = ref(false);
const copyError = ref<string | null>(null);

watch(() => props.isOpen, (newVal) => {
  if (newVal) {
    isCopied.value = false;
    copyError.value = null;
  }
});

const showCopiedState = () => {
  isCopied.value = true;
  setTimeout(() => {
    isCopied.value = false;
  }, 2000);
};

const copyToClipboard = async () => {
  if (!props.pinCode) return;
  copyError.value = null;

  if (navigator.clipboard && window.isSecureContext) {
    try {
      await navigator.clipboard.writeText(props.pinCode);
      showCopiedState();
      return;
    } catch (err) {
      console.warn('Modern Clipboard API gagal, beralih ke fallback...', err);
    }
  }

  try {
    const textArea = document.createElement('textarea');
    textArea.value = props.pinCode;
    textArea.style.position = 'fixed';
    textArea.style.left = '-999999px';
    textArea.style.top = '-999999px';
    document.body.appendChild(textArea);
    textArea.select();
    document.execCommand('copy');
    textArea.remove();
    showCopiedState();
  } catch (err) {
    console.error('Semua metode copy gagal: ', err);
    copyError.value = `Automatic copy failed. Please copy the PIN manually: ${props.pinCode}`;
  }
};
</script>

<template>
  <Transition name="modal">
    <div 
      v-if="isOpen" 
      class="fixed inset-0 z-[60] flex items-center justify-center p-4 bg-text-primary/40 backdrop-blur-sm"
      @mousedown.self="!pinCode && emit('close')"
    >
      <div
        ref="dialogPanel"
        role="dialog"
        aria-modal="true"
        :aria-labelledby="titleId"
        tabindex="-1"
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

        <!-- PIN / Credentials (optional) -->
        <div v-if="pinCode" class="w-full bg-black/5 border border-black/10 rounded-2xl p-5 mb-6 text-left">
          <p class="text-xs text-text-secondary uppercase tracking-widest font-bold mb-1">
            Generated PIN for @{{ username }}
          </p>
          <p class="text-4xl font-mono font-bold text-text-primary tracking-widest mb-4">{{ pinCode }}</p>

          <button 
            type="button"
            @click="copyToClipboard"
            class="w-full py-2.5 rounded-xl text-sm font-bold transition-colors flex items-center justify-center gap-2"
            :class="isCopied ? 'bg-emerald-500/20 text-emerald-600 border border-emerald-500/30' : 'bg-surface text-text-primary border border-border hover:bg-background'"
          >
            <svg v-if="isCopied" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" /></svg>
            <svg v-else class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M8 5H6a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2v-1M8 5a2 2 0 002 2h2a2 2 0 002-2M8 5a2 2 0 012-2h2a2 2 0 012 2m0 0h2a2 2 0 012 2v3m2 4H10m0 0l3-3m-3 3l3 3" /></svg>
            <span>{{ isCopied ? 'Copied to Clipboard!' : 'Copy PIN Code' }}</span>
          </button>
          <p v-if="copyError" class="mt-3 text-xs text-amber-700 text-left leading-relaxed">
            {{ copyError }}
          </p>
        </div>

        <!-- Button -->
        <button 
          @click="emit('close')"
          class="w-full py-3 px-6 text-sm font-semibold text-white bg-primary hover:bg-primary/90 rounded-xl transition-[background-color,box-shadow,opacity] duration-200 shadow-md shadow-primary/20"
        >
          {{ closeText }}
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
