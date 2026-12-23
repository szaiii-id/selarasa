<script setup lang="ts">
import { useDateFormat } from '@/shared/composables/useDateFormat';
import { formatOrderMoney } from '../utils/format';
import type { BackOfficeOrderSummary } from '@shared/types/order';

const props = defineProps<{
  orders: BackOfficeOrderSummary[];
  isLoading: boolean;
  errorMessage: string | null;
  pagination: { current_page: number; last_page: number; per_page: number; total: number };
}>();

const emit = defineEmits<{
  (e: 'view', orderId: number): void;
  (e: 'page-change', page: number): void;
  (e: 'retry'): void;
}>();

const { formatDateTime } = useDateFormat();

const statusLabel = (status: string): string => (status === 'voided' ? 'Dibatalkan' : 'Selesai');
</script>

<template>
  <div class="rounded-2xl border border-custom-border bg-surface/60 overflow-hidden">
    <!-- Loading -->
    <div v-if="isLoading" class="py-20 text-center text-sm text-text-secondary">
      Memuat pesanan...
    </div>

    <!-- Error -->
    <div v-else-if="errorMessage" class="py-16 text-center">
      <p class="text-sm text-error font-semibold">{{ errorMessage }}</p>
      <button
        type="button"
        class="mt-3 rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold hover:bg-white/60"
        @click="emit('retry')"
      >
        Coba lagi
      </button>
    </div>

    <!-- Empty -->
    <div v-else-if="orders.length === 0" class="py-20 text-center">
      <p class="text-sm font-semibold">Tidak ada pesanan</p>
      <p class="mt-1 text-xs text-text-secondary">Ubah filter atau rentang tanggal.</p>
    </div>

    <!-- Table -->
    <div v-else class="overflow-x-auto">
      <table class="w-full min-w-[1100px] text-left text-xs">
        <thead class="border-b border-custom-border bg-background/60 text-[10px] uppercase tracking-wide text-text-secondary">
          <tr>
            <th class="px-4 py-3 font-bold">Order</th>
            <th class="px-4 py-3 font-bold">Outlet</th>
            <th class="px-4 py-3 font-bold">Kasir</th>
            <th class="px-4 py-3 font-bold">Shift</th>
            <th class="px-4 py-3 font-bold">Kanal</th>
            <th class="px-4 py-3 font-bold">Status</th>
            <th class="px-4 py-3 font-bold text-right">Grand total</th>
            <th class="px-4 py-3 font-bold text-right">Komisi</th>
            <th class="px-4 py-3 font-bold text-right">Pendapatan bersih</th>
            <th class="px-4 py-3 font-bold text-right">Payout</th>
            <th class="px-4 py-3 font-bold text-right">HPP</th>
            <th class="px-4 py-3 font-bold">Peringatan</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="order in orders"
            :key="order.id"
            class="border-b border-custom-border/50 last:border-0 hover:bg-white/40 cursor-pointer"
            @click="emit('view', order.id)"
          >
            <td class="px-4 py-3">
              <button
                type="button"
                class="font-bold text-primary hover:underline"
                @click.stop="emit('view', order.id)"
              >
                {{ order.order_number }}
              </button>
              <p class="text-[10px] text-text-secondary">{{ formatDateTime(order.completed_at) }}</p>
            </td>
            <td class="px-4 py-3">{{ order.outlet.code ?? '-' }}</td>
            <td class="px-4 py-3">{{ order.cashier?.name ?? '-' }}</td>
            <td class="px-4 py-3">{{ order.shift?.name ?? '-' }}</td>
            <td class="px-4 py-3">
              <span class="font-semibold">{{ order.channel.name }}</span>
              <span class="ml-1 rounded-full bg-black/5 px-2 py-0.5 text-[10px] uppercase">
                {{ order.channel.type }}
              </span>
            </td>
            <td class="px-4 py-3">
              <span
                class="rounded-full px-2 py-0.5 text-[10px] font-bold uppercase"
                :class="order.status === 'voided' ? 'bg-error/10 text-error' : 'bg-success/10 text-success'"
              >
                {{ statusLabel(order.status) }}
              </span>
            </td>
            <td class="px-4 py-3 text-right tabular-nums font-semibold">
              {{ formatOrderMoney(order.grand_total) }}
            </td>
            <td class="px-4 py-3 text-right tabular-nums">{{ formatOrderMoney(order.commission_amount) }}</td>
            <td class="px-4 py-3 text-right tabular-nums">{{ formatOrderMoney(order.net_proceeds) }}</td>
            <td class="px-4 py-3 text-right tabular-nums">{{ formatOrderMoney(order.merchant_payout_estimate) }}</td>
            <td class="px-4 py-3 text-right tabular-nums">{{ formatOrderMoney(order.total_hpp) }}</td>
            <td class="px-4 py-3">
              <span
                v-if="order.has_stock_warning"
                class="inline-flex items-center gap-1 rounded-full bg-warning/10 px-2 py-0.5 text-[10px] font-bold text-warning"
                title="HPP tidak lengkap"
              >
                HPP
              </span>
              <span
                v-if="order.is_grace_period_order"
                class="ml-1 inline-flex items-center rounded-full bg-primary/10 px-2 py-0.5 text-[10px] font-bold text-primary"
                title="Transaksi grace period"
              >
                Grace
              </span>
              <span
                v-if="!order.has_stock_warning && !order.is_grace_period_order"
                class="text-text-secondary"
              >
                -
              </span>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- Pagination -->
    <footer
      v-if="!isLoading && !errorMessage && orders.length > 0"
      class="flex items-center justify-between border-t border-custom-border px-4 py-3 text-[11px] text-text-secondary"
    >
      <span>
        Halaman {{ props.pagination.current_page }} dari {{ props.pagination.last_page }} ·
        {{ props.pagination.total }} pesanan
      </span>
      <div class="flex gap-2">
        <button
          type="button"
          class="rounded-lg border border-custom-border px-3 py-1.5 font-semibold disabled:opacity-40"
          :disabled="props.pagination.current_page <= 1"
          @click="emit('page-change', props.pagination.current_page - 1)"
        >
          Sebelumnya
        </button>
        <button
          type="button"
          class="rounded-lg border border-custom-border px-3 py-1.5 font-semibold disabled:opacity-40"
          :disabled="props.pagination.current_page >= props.pagination.last_page"
          @click="emit('page-change', props.pagination.current_page + 1)"
        >
          Berikutnya
        </button>
      </div>
    </footer>
  </div>
</template>
