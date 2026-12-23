<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { newIdempotencyKey } from '@shared/utils/idempotencyKey';
import { useDateFormat } from '@/shared/composables/useDateFormat';
import { formatOrderMoney } from '../utils/format';
import type { BackOfficeOrderDetail, OrderError } from '@shared/types/order';

const props = defineProps<{
  isOpen: boolean;
  order: BackOfficeOrderDetail | null;
  isLoading: boolean;
  errorMessage: string | null;
  isVoiding: boolean;
  voidError: OrderError | null;
  voidReplayed: boolean;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'void', payload: { expected_version: number; reason: string; idempotency_key: string }): void;
}>();

const { formatDateTime } = useDateFormat();

const reason = ref('');
const idempotencyKey = ref(newIdempotencyKey());

const isVoided = computed(() => props.order?.status === 'voided');

const canVoid = computed(() => {
  if (props.order === null || isVoided.value || props.isVoiding) return false;

  const length = reason.value.trim().length;

  return length >= 5 && length <= 255;
});

watch(
  () => props.isOpen,
  (isOpen) => {
    if (!isOpen) return;

    reason.value = '';
    idempotencyKey.value = newIdempotencyKey();
  },
);

const submitVoid = (): void => {
  if (!canVoid.value || props.order === null) return;

  emit('void', {
    expected_version: props.order.version,
    reason: reason.value.trim(),
    idempotency_key: idempotencyKey.value,
  });
};
</script>

<template>
  <Teleport to="body">
    <div
      v-if="isOpen"
      class="fixed inset-0 z-[120] flex items-center justify-center bg-text-primary/40 p-4 backdrop-blur-sm"
      @mousedown.self="emit('close')"
    >
      <div
        role="dialog"
        aria-modal="true"
        aria-labelledby="order-detail-title"
        class="flex max-h-[92vh] w-full max-w-3xl flex-col overflow-hidden rounded-[2rem] bg-surface shadow-xl"
      >
        <!-- Header -->
        <header class="flex items-start justify-between gap-3 border-b border-custom-border px-6 py-5">
          <div>
            <h3 id="order-detail-title" class="text-lg font-bold">Rincian Pesanan</h3>
            <p class="mt-1 text-xs text-text-secondary">
              {{ order?.order_number ?? 'Memuat...' }}
            </p>
          </div>
          <div class="flex items-center gap-3">
            <span
              v-if="order"
              class="rounded-full px-3 py-1 text-[10px] font-bold uppercase"
              :class="isVoided ? 'bg-error/10 text-error' : 'bg-success/10 text-success'"
            >
              {{ isVoided ? 'Dibatalkan' : 'Selesai' }}
            </span>
            <button
              type="button"
              aria-label="Tutup dialog"
              class="rounded-full p-2 text-text-secondary transition-colors hover:bg-custom-border/50 hover:text-text-primary"
              @click="emit('close')"
            >
              <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
              </svg>
            </button>
          </div>
        </header>

        <!-- Body -->
        <div class="flex-1 overflow-y-auto px-6 py-5 space-y-5">
          <p v-if="isLoading" class="py-16 text-center text-sm text-text-secondary">
            Memuat rincian pesanan...
          </p>

          <div v-else-if="errorMessage" class="py-12 text-center">
            <p class="text-sm font-semibold text-error">{{ errorMessage }}</p>
          </div>

          <template v-else-if="order">
            <!-- Meta -->
            <section class="grid grid-cols-2 gap-3 rounded-2xl border border-custom-border p-4 text-xs md:grid-cols-4">
              <div>
                <p class="text-[10px] uppercase text-text-secondary">Outlet</p>
                <p class="font-semibold">{{ order.outlet?.name ?? '-' }} ({{ order.outlet?.code ?? '-' }})</p>
              </div>
              <div>
                <p class="text-[10px] uppercase text-text-secondary">Kasir</p>
                <p class="font-semibold">{{ order.cashier?.name ?? '-' }}</p>
              </div>
              <div>
                <p class="text-[10px] uppercase text-text-secondary">Shift</p>
                <p class="font-semibold">#{{ order.cashier_shift_id }}</p>
              </div>
              <div>
                <p class="text-[10px] uppercase text-text-secondary">Kanal</p>
                <p class="font-semibold">{{ order.channel.name }} · {{ order.channel.type }}</p>
              </div>
              <div>
                <p class="text-[10px] uppercase text-text-secondary">Waktu</p>
                <p class="font-semibold">{{ formatDateTime(order.completed_at) }}</p>
              </div>
              <div>
                <p class="text-[10px] uppercase text-text-secondary">Grace period</p>
                <p class="font-semibold">{{ order.is_grace_period_order ? 'Ya' : 'Tidak' }}</p>
              </div>
              <div>
                <p class="text-[10px] uppercase text-text-secondary">Peringatan stok</p>
                <p class="font-semibold">{{ order.has_stock_warning ? 'Ya' : 'Tidak' }}</p>
              </div>
              <div>
                <p class="text-[10px] uppercase text-text-secondary">Status HPP</p>
                <p class="font-semibold">{{ order.hpp_status }}</p>
              </div>
            </section>

            <!-- Amounts + financials -->
            <section class="grid gap-3 md:grid-cols-2">
              <div class="rounded-2xl border border-custom-border p-4 text-xs space-y-1.5">
                <h4 class="mb-2 text-sm font-bold">Rincian Tagihan</h4>
                <div class="flex justify-between"><span class="text-text-secondary">Subtotal</span><span class="tabular-nums">{{ formatOrderMoney(order.amounts.subtotal_amount) }}</span></div>
                <div class="flex justify-between"><span class="text-text-secondary">Service charge</span><span class="tabular-nums">{{ formatOrderMoney(order.amounts.service_charge_amount) }}</span></div>
                <div class="flex justify-between"><span class="text-text-secondary">Pajak item</span><span class="tabular-nums">{{ formatOrderMoney(order.amounts.item_tax_amount) }}</span></div>
                <div class="flex justify-between"><span class="text-text-secondary">Pajak service charge</span><span class="tabular-nums">{{ formatOrderMoney(order.amounts.service_charge_tax_amount) }}</span></div>
                <div class="flex justify-between"><span class="text-text-secondary">Total pajak</span><span class="tabular-nums">{{ formatOrderMoney(order.amounts.tax_amount) }}</span></div>
                <div class="flex justify-between"><span class="text-text-secondary">Pembulatan</span><span class="tabular-nums">{{ formatOrderMoney(order.amounts.rounding_amount) }}</span></div>
                <div class="flex justify-between border-t border-custom-border pt-2 font-black"><span>Grand total</span><span class="tabular-nums">{{ formatOrderMoney(order.amounts.grand_total) }}</span></div>
              </div>

              <div class="rounded-2xl border border-custom-border p-4 text-xs space-y-1.5">
                <h4 class="mb-2 text-sm font-bold">Finansial</h4>
                <div class="flex justify-between"><span class="text-text-secondary">Komisi</span><span class="tabular-nums">{{ formatOrderMoney(order.financials.commission_amount) }}</span></div>
                <div class="flex justify-between"><span class="text-text-secondary">Pendapatan bersih</span><span class="tabular-nums">{{ formatOrderMoney(order.financials.net_proceeds) }}</span></div>
                <div class="flex justify-between"><span class="text-text-secondary">Perkiraan payout</span><span class="tabular-nums">{{ formatOrderMoney(order.financials.merchant_payout_estimate) }}</span></div>
                <div class="flex justify-between"><span class="text-text-secondary">Total HPP</span><span class="tabular-nums">{{ formatOrderMoney(order.financials.total_hpp) }}</span></div>
                <div class="flex justify-between"><span class="text-text-secondary">Gross margin</span><span class="tabular-nums">{{ formatOrderMoney(order.financials.gross_margin) }}</span></div>
              </div>
            </section>

            <!-- Items -->
            <section class="rounded-2xl border border-custom-border p-4">
              <h4 class="mb-3 text-sm font-bold">Item</h4>
              <div class="space-y-3 text-xs">
                <div v-for="item in order.items" :key="item.id" class="rounded-xl bg-background/60 p-3">
                  <div class="flex justify-between gap-2">
                    <span class="font-semibold">{{ item.product_name }} · {{ item.variant_name }} × {{ item.quantity }}</span>
                    <span class="tabular-nums font-semibold">{{ formatOrderMoney(item.line_subtotal) }}</span>
                  </div>
                  <p class="mt-1 text-[10px] text-text-secondary">
                    {{ item.sku }} · unit {{ formatOrderMoney(item.unit_price) }} · HPP {{ formatOrderMoney(item.line_hpp) }} ({{ item.hpp_status }})
                  </p>
                  <ul v-if="item.modifiers.length" class="mt-1 list-disc pl-4 text-[10px] text-text-secondary">
                    <li v-for="modifier in item.modifiers" :key="modifier.modifier_option_id">
                      {{ modifier.group_name }}: {{ modifier.option_name }}
                      (+{{ formatOrderMoney(modifier.price_delta) }})
                    </li>
                  </ul>
                  <p v-if="item.notes" class="mt-1 text-[10px] italic text-text-secondary">{{ item.notes }}</p>
                </div>
              </div>
            </section>

            <!-- Payments -->
            <section class="rounded-2xl border border-custom-border p-4 text-xs">
              <h4 class="mb-3 text-sm font-bold">Pembayaran</h4>
              <div v-for="payment in order.payments" :key="payment.id" class="flex flex-wrap justify-between gap-2 border-b border-custom-border/50 py-1.5 last:border-0">
                <span class="font-semibold uppercase">{{ payment.payment_method }}</span>
                <span class="tabular-nums">{{ formatOrderMoney(payment.amount) }}</span>
                <span class="text-text-secondary">
                  Tunai: {{ formatOrderMoney(payment.cash_received) }} · Kembalian:
                  {{ formatOrderMoney(payment.change_amount) }}
                </span>
                <span v-if="payment.external_reference" class="text-text-secondary">
                  Ref: {{ payment.external_reference }}
                </span>
              </div>
            </section>

            <!-- Stock movements -->
            <section class="rounded-2xl border border-custom-border p-4 text-xs">
              <h4 class="mb-3 text-sm font-bold">Mutasi Stok</h4>
              <p v-if="order.stock_movements.length === 0" class="text-text-secondary">
                Tidak ada mutasi stok untuk pesanan ini.
              </p>
              <ul v-else class="space-y-2">
                <li v-for="movement in order.stock_movements" :key="movement.id" class="flex flex-wrap items-center justify-between gap-2 rounded-xl bg-background/60 px-3 py-2">
                  <span class="rounded-full px-2 py-0.5 text-[10px] font-bold uppercase"
                    :class="movement.movement_type === 'SALE_REVERSAL' ? 'bg-success/10 text-success' : 'bg-warning/10 text-warning'">
                    {{ movement.movement_type }}
                  </span>
                  <span class="font-semibold">{{ movement.raw_material.name }} ({{ movement.raw_material.sku }})</span>
                  <span class="tabular-nums">{{ movement.qty_delta }}</span>
                  <span class="text-text-secondary">unit cost {{ formatOrderMoney(movement.unit_cost) }}</span>
                  <span v-if="movement.reference_movement_id" class="text-text-secondary">
                    ← #{{ movement.reference_movement_id }}
                  </span>
                </li>
              </ul>
            </section>

            <!-- Void -->
            <section class="rounded-2xl border border-error/20 bg-error/5 p-4">
              <h4 class="text-sm font-bold text-error">Pembatalan</h4>

              <div v-if="isVoided" class="mt-2 text-xs text-text-secondary space-y-1">
                <p>Dibatalkan pada {{ formatDateTime(order.void.voided_at) }}</p>
                <p>Alasan: {{ order.void.void_reason ?? '-' }}</p>
                <p>Oleh user: {{ order.void.voided_by ?? '-' }}</p>
              </div>

              <template v-else>
                <p
                  v-if="order.shift_is_open && (order.cash_paid_total !== '0.00' || order.non_cash_direct_paid_total !== '0.00')"
                  class="mt-2 rounded-xl border border-warning/30 bg-warning/10 p-3 text-[11px] font-semibold text-warning"
                >
                  Shift masih terbuka.
                  <template v-if="order.cash_paid_total !== '0.00'">
                    Kembalikan fisik tunai {{ formatOrderMoney(order.cash_paid_total) }} dari laci.
                  </template>
                  <template v-if="order.non_cash_direct_paid_total !== '0.00'">
                    Non-tunai {{ formatOrderMoney(order.non_cash_direct_paid_total) }} harus di-refund manual di luar laci.
                  </template>
                </p>

                <p class="mt-1 text-[11px] text-text-secondary">
                  Versi order saat ini: <strong>#{{ order.version }}</strong>. Tindakan ini tidak dapat dibatalkan.
                </p>

                <label class="mt-3 block">
                  <span class="text-[11px] font-semibold">Alasan pembatalan (5–255 karakter)</span>
                  <textarea
                    v-model="reason"
                    rows="3"
                    maxlength="255"
                    class="mt-1 w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-xs"
                  ></textarea>
                  <span class="text-[10px] text-text-secondary">{{ reason.trim().length }}/255</span>
                </label>

                <div v-if="voidError" class="mt-3 rounded-xl border border-error/30 bg-surface p-3 text-[11px] text-error space-y-1">
                  <p class="font-bold">{{ voidError.message }}</p>
                  <p v-if="voidError.code === 'already_voided'">Pesanan ini sudah dibatalkan sebelumnya.</p>
                  <p v-if="voidError.code === 'version_conflict'">Versi order berubah. Tutup lalu buka ulang detail pesanan.</p>
                  <ul v-if="voidError.changes?.length" class="list-disc pl-4">
                    <li v-for="(change, index) in voidError.changes" :key="index">{{ change.type }}</li>
                  </ul>
                  <ul v-if="voidError.validationErrors" class="list-disc pl-4">
                    <li v-for="(messages, field) in voidError.validationErrors" :key="field">
                      {{ field }}: {{ messages.join(', ') }}
                    </li>
                  </ul>
                </div>

                <p v-if="voidReplayed" class="mt-3 rounded-xl bg-success/10 p-3 text-[11px] font-semibold text-success">
                  Pembatalan ini adalah replay idempoten; tidak ada mutasi baru.
                </p>

                <button
                  type="button"
                  class="mt-3 rounded-xl bg-error px-4 py-2 text-xs font-bold text-white disabled:opacity-40"
                  :disabled="!canVoid"
                  @click="submitVoid"
                >
                  {{ isVoiding ? 'Membatalkan...' : 'Batalkan Pesanan' }}
                </button>
              </template>
            </section>
          </template>
        </div>
      </div>
    </div>
  </Teleport>
</template>
