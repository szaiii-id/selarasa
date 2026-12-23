<script setup lang="ts">
import { ref, watch } from 'vue';
import { useOrderStore } from '@/features/order/stores/orderStore';
import AlertBanner from '@/shared/components/common/AlertBanner.vue';
import { formatRupiah, toMinorUnits } from '@shared/utils/money';
import { useModalFocus } from '@shared/composables/useModalFocus';

const props = defineProps<{
  isOpen: boolean;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'select', orderId: number): void;
  (e: 'shift-ended', code: 'no_open_shift' | 'shift_not_open'): void;
}>();

const orderStore = useOrderStore();
const panel = ref<HTMLElement | null>(null);

useModalFocus(panel, () => props.isOpen, {
  onClose: () => emit('close'),
});

const reload = async (): Promise<void> => {
  await orderStore.loadHistory();

  const code = orderStore.error?.code;

  if (code === 'no_open_shift' || code === 'shift_not_open') {
    emit('shift-ended', code);
  }
};

const formatTime = (value: string): string =>
  new Date(value).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });

watch(
  () => props.isOpen,
  (isOpen) => {
    if (isOpen) {
      orderStore.clearHistory();
      void reload();
    }
  },
  { immediate: true },
);
</script>

<template>
  <Teleport to="body">
    <div
      v-if="isOpen"
      class="fixed inset-0 z-[150] flex justify-end bg-black/40 backdrop-blur-sm"
      @click.self="emit('close')"
    >
      <div
        ref="panel"
        role="dialog"
        aria-modal="true"
        aria-labelledby="history-title"
        tabindex="-1"
        class="h-full w-full max-w-md bg-surface shadow-2xl flex flex-col outline-none"
      >
        <header class="p-5 border-b border-custom-border/50 flex items-center justify-between">
          <div>
            <h2 id="history-title" class="text-sm font-bold">Shift Orders</h2>
            <p class="text-[11px] text-text-secondary mt-0.5">Transactions of your open shift</p>
          </div>
          <button
            type="button"
            class="rounded-xl border border-custom-border px-3 py-1.5 text-[11px] font-semibold hover:bg-white/60"
            @click="emit('close')"
          >
            Close
          </button>
        </header>

        <div class="flex-1 overflow-y-auto p-4 space-y-2">
          <div v-if="orderStore.isHistoryLoading" class="py-16 text-center text-sm text-text-secondary">
            Loading orders...
          </div>

          <AlertBanner
            v-else-if="orderStore.error"
            :message="orderStore.error.message"
            type="error"
          />

          <p
            v-else-if="orderStore.history.length === 0"
            class="py-16 text-center text-sm text-text-secondary"
          >
            No orders in this shift yet.
          </p>

          <button
            v-for="order in orderStore.history"
            :key="order.id"
            type="button"
            class="w-full rounded-xl border border-custom-border p-3 text-left text-xs hover:bg-white/60"
            @click="emit('select', order.id)"
          >
            <div class="flex items-center justify-between gap-2">
              <span class="font-bold truncate">{{ order.order_number }}</span>
              <span class="tabular-nums font-bold">{{ formatRupiah(toMinorUnits(order.grand_total)) }}</span>
            </div>
            <div class="mt-1 flex items-center justify-between text-[10px] text-text-secondary">
              <span>
                {{ formatTime(order.completed_at) }} · {{ order.channel.name }} ·
                {{ order.item_count }} item(s)
              </span>
              <span
                class="rounded-full px-2 py-0.5 font-bold uppercase"
                :class="order.status === 'voided' ? 'bg-error/10 text-error' : 'bg-success/10 text-success'"
              >
                {{ order.status }}
              </span>
            </div>
          </button>
        </div>

        <footer class="p-4 border-t border-custom-border/50">
          <button
            type="button"
            class="w-full rounded-xl border border-custom-border px-4 py-2.5 text-xs font-semibold hover:bg-white/60 disabled:opacity-40"
            :disabled="orderStore.isHistoryLoading"
            @click="reload"
          >
            Refresh
          </button>
        </footer>
      </div>
    </div>
  </Teleport>
</template>
