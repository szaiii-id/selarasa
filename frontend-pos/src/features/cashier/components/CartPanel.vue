<script setup lang="ts">
import { formatCurrency } from '@/shared/utils/currency';
import type { CartItem } from '@/features/cashier/types/cashier';

defineProps<{
  items: CartItem[];
  note: string;
  total: number;
  checkoutDisabled: boolean;
}>();

const emit = defineEmits<{
  (e: 'remove', index: number): void;
  (e: 'increment', index: number): void;
  (e: 'decrement', index: number): void;
  (e: 'clear'): void;
  (e: 'update:note', value: string): void;
  (e: 'checkout'): void;
}>();

const onNoteInput = (event: Event): void => {
  emit('update:note', (event.target as HTMLTextAreaElement).value);
};
</script>

<template>
  <div class="w-full lg:w-[380px] xl:w-[420px] flex flex-col bg-surface/50 backdrop-blur-md border border-white/60 shadow-[0_8px_30px_rgb(0,0,0,0.04)] rounded-3xl overflow-hidden shrink-0">
    <div class="p-5 border-b border-custom-border/50 bg-surface/40 flex items-center justify-between shrink-0">
      <h2 class="text-lg font-bold text-text-primary">Cart ({{ items.length }})</h2>
      <button v-if="items.length > 0" @click="emit('clear')" class="text-xs font-semibold text-error hover:underline cursor-pointer">
        Clear All
      </button>
    </div>

    <div class="flex-1 p-5 overflow-y-auto bg-background/30">
      <div v-if="items.length === 0" class="h-full flex flex-col items-center justify-center text-text-secondary opacity-60">
        <svg aria-hidden="true" class="w-16 h-16 mb-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5"><path stroke-linecap="round" stroke-linejoin="round" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z" /></svg>
        <p class="font-medium">Cart is empty</p>
        <p class="text-xs mt-1">Select products from the left</p>
      </div>

      <div v-else class="space-y-3">
        <div v-for="(item, index) in items" :key="index" class="bg-surface p-3 rounded-2xl border border-custom-border/40 flex gap-3 shadow-sm">
          <div class="flex-1 min-w-0">
            <p class="font-semibold text-text-primary text-sm truncate">{{ item.name }}</p>
            <p class="text-primary font-bold text-sm">{{ formatCurrency(item.price) }}</p>
          </div>

          <div class="flex flex-col items-end justify-between">
            <button @click="emit('remove', index)" aria-label="Remove item" class="text-error/70 hover:text-error p-1 cursor-pointer outline-none focus-visible:ring-2 focus-visible:ring-error/40 rounded">
              <svg aria-hidden="true" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
            </button>

            <div class="flex items-center gap-2 bg-background rounded-lg p-1 border border-custom-border/30 mt-1">
              <button @click="emit('decrement', index)" aria-label="Decrease quantity" class="w-6 h-6 flex items-center justify-center bg-surface rounded shadow-sm text-text-primary font-bold cursor-pointer hover:bg-primary/5">-</button>
              <span class="text-xs font-bold w-4 text-center">{{ item.qty }}</span>
              <button @click="emit('increment', index)" aria-label="Increase quantity" class="w-6 h-6 flex items-center justify-center bg-surface rounded shadow-sm text-text-primary font-bold cursor-pointer hover:bg-primary/5">+</button>
            </div>
          </div>
        </div>
      </div>
    </div>

    <div class="bg-surface border-t border-custom-border/50 shrink-0">
      <div class="px-5 pt-4 pb-2">
        <div class="relative">
          <div class="absolute inset-y-0 left-0 pl-3 flex items-start pt-3 pointer-events-none">
            <svg aria-hidden="true" class="w-4 h-4 text-text-secondary" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
              <path stroke-linecap="round" stroke-linejoin="round" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
            </svg>
          </div>
          <textarea
            :value="note"
            @input="onNoteInput"
            aria-label="Order note"
            rows="2"
            placeholder="Note (Takeaway, Table number, etc.)..."
            class="w-full pl-9 pr-3 py-2.5 bg-background border border-custom-border/50 rounded-xl text-sm outline-none focus-visible:border-primary focus-visible:bg-surface focus-visible:ring-1 focus-visible:ring-primary/20 transition-colors resize-none text-text-primary placeholder-text-secondary/70"
          ></textarea>
        </div>
      </div>

      <div class="px-5 pb-5 pt-2">
        <div class="flex justify-between items-center mb-4">
          <span class="text-text-secondary font-semibold">Total Amount</span>
          <span class="text-2xl font-black text-primary">{{ formatCurrency(total) }}</span>
        </div>

        <button
          @click="emit('checkout')"
          :disabled="items.length === 0 || checkoutDisabled"
          class="w-full py-4 bg-primary text-surface font-bold rounded-2xl shadow-lg hover:bg-primary/90 transition-colors flex items-center justify-center gap-2 disabled:opacity-50 disabled:cursor-not-allowed cursor-pointer"
        >
          <svg aria-hidden="true" class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
            <path stroke-linecap="round" stroke-linejoin="round" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z" />
          </svg>
          <span>PAY NOW</span>
        </button>
      </div>
    </div>
  </div>
</template>
