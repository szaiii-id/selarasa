<script setup lang="ts">
import { computed, ref } from 'vue';
import { formatRupiah, toMinorUnits } from '@shared/utils/money';
import { useModalFocus } from '@shared/composables/useModalFocus';
import type { PosOrder } from '@shared/types/order';

const props = defineProps<{
  isOpen: boolean;
  order: PosOrder | null;
  canRefund?: boolean;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'refund', order: PosOrder): void;
}>();

const canRefund = computed(() =>
  Boolean(props.canRefund) && props.order?.status === 'completed',
);

const panel = ref<HTMLElement | null>(null);

useModalFocus(panel, () => props.isOpen, {
  onClose: () => emit('close'),
});

const print = (): void => {
  window.print();
};

const formatDateTime = (value: string): string =>
  new Date(value).toLocaleString('id-ID', {
    dateStyle: 'medium',
    timeStyle: 'short',
  });
</script>

<template>
  <Teleport to="body">
    <div
      v-if="isOpen && order"
      class="fixed inset-0 z-[160] flex items-center justify-center bg-black/40 p-4 backdrop-blur-sm"
      @click.self="emit('close')"
    >
      <div
        ref="panel"
        role="dialog"
        aria-modal="true"
        aria-labelledby="receipt-title"
        tabindex="-1"
        class="max-h-full w-full max-w-sm overflow-y-auto rounded-2xl bg-surface p-6 shadow-2xl outline-none"
      >
        <div class="order-receipt-print">
          <div class="text-center">
            <h2 id="receipt-title" class="text-sm font-black uppercase tracking-widest">SelaRasa</h2>
            <p class="text-[11px] text-text-secondary mt-1">{{ order.order_number }}</p>
            <p class="text-[10px] text-text-secondary">{{ formatDateTime(order.completed_at) }}</p>
            <p class="text-[10px] text-text-secondary">
              {{ order.channel.name }} · {{ order.status }}
            </p>
          </div>

          <div class="my-4 border-t border-dashed border-custom-border" />

          <ul class="space-y-2 text-[11px]">
            <li v-for="item in order.items" :key="item.id">
              <div class="flex justify-between gap-2">
                <span class="font-semibold">
                  {{ item.product_name }} · {{ item.variant_name }} × {{ item.quantity }}
                </span>
                <span class="tabular-nums">{{ formatRupiah(toMinorUnits(item.line_subtotal)) }}</span>
              </div>
              <p v-if="item.modifiers.length" class="text-[10px] text-text-secondary pl-2">
                + {{ item.modifiers.map((modifier) => modifier.option_name).join(', ') }}
              </p>
              <p v-if="item.notes" class="text-[10px] text-text-secondary pl-2 italic">
                {{ item.notes }}
              </p>
            </li>
          </ul>

          <div class="my-4 border-t border-dashed border-custom-border" />

          <div class="space-y-1 text-[11px]">
            <div class="flex justify-between">
              <span class="text-text-secondary">Subtotal</span>
              <span class="tabular-nums">{{ formatRupiah(toMinorUnits(order.subtotal_amount)) }}</span>
            </div>
            <div v-if="order.service_charge_amount !== '0.00'" class="flex justify-between">
              <span class="text-text-secondary">Service charge</span>
              <span class="tabular-nums">{{ formatRupiah(toMinorUnits(order.service_charge_amount)) }}</span>
            </div>
            <div v-if="order.tax_amount !== '0.00'" class="flex justify-between">
              <span class="text-text-secondary">Tax{{ order.tax_inclusive ? ' (incl.)' : '' }}</span>
              <span class="tabular-nums">{{ formatRupiah(toMinorUnits(order.tax_amount)) }}</span>
            </div>
            <div v-if="order.rounding_amount !== '0.00'" class="flex justify-between">
              <span class="text-text-secondary">Rounding</span>
              <span class="tabular-nums">{{ formatRupiah(toMinorUnits(order.rounding_amount)) }}</span>
            </div>
            <div class="flex justify-between border-t border-custom-border pt-2 text-sm font-black">
              <span>Total</span>
              <span class="tabular-nums">{{ formatRupiah(toMinorUnits(order.grand_total)) }}</span>
            </div>
          </div>

          <div v-if="order.payments.length" class="mt-3 space-y-2 text-[11px]">
            <div v-for="payment in order.payments" :key="payment.id" class="space-y-0.5" :data-testid="`receipt-payment-${payment.id}`">
              <div class="flex justify-between font-semibold">
                <span class="uppercase">
                  {{ payment.payment_method }}
                  <span v-if="payment.status === 'voided'" class="text-[10px] text-error">(void)</span>
                </span>
                <span class="tabular-nums">{{ formatRupiah(toMinorUnits(payment.applied_amount ?? payment.amount)) }}</span>
              </div>
              <div v-if="payment.external_payment_id" class="flex justify-between text-[10px]">
                <span class="text-text-secondary">QR Ref</span>
                <span>{{ payment.external_payment_id }}</span>
              </div>
              <div v-if="payment.reference_number" class="flex justify-between text-[10px]">
                <span class="text-text-secondary">Ref</span>
                <span>{{ payment.reference_number }}</span>
              </div>
              <div v-if="payment.issuer_label" class="flex justify-between text-[10px]">
                <span class="text-text-secondary">Penerbit</span>
                <span>{{ payment.issuer_label }}</span>
              </div>
              <div v-if="payment.card_last4" class="flex justify-between text-[10px]">
                <span class="text-text-secondary">Kartu</span>
                <span>•••• {{ payment.card_last4 }}</span>
              </div>
              <div v-if="payment.payment_method === 'cash'" class="flex justify-between text-[10px]">
                <span class="text-text-secondary">Tunai / kembali</span>
                <span class="tabular-nums">
                  {{ formatRupiah(toMinorUnits(payment.cash_received ?? '0')) }} /
                  {{ formatRupiah(toMinorUnits(payment.change_amount)) }}
                </span>
              </div>
            </div>

            <div v-if="order.rounding_amount !== '0.00'" class="flex justify-between font-semibold">
              <span>Pembulatan Tunai</span>
              <span class="tabular-nums">{{ formatRupiah(toMinorUnits(order.rounding_amount)) }}</span>
            </div>
            <div class="flex justify-between border-t border-custom-border pt-1 font-black">
              <span>Total Dibayar</span>
              <span class="tabular-nums">{{ formatRupiah(toMinorUnits(order.total_paid)) }}</span>
            </div>
          </div>

          <p v-if="order.customer_note" class="mt-3 text-[10px] text-text-secondary italic">
            Note: {{ order.customer_note }}
          </p>

          <p class="mt-5 text-center text-[10px] text-text-secondary">Terima kasih!</p>
        </div>

        <div class="mt-5 flex flex-wrap gap-2 print:hidden">
          <button
            type="button"
            class="flex-1 rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold hover:bg-white/60"
            @click="print"
          >
            Print Receipt
          </button>
          <button
            v-if="canRefund"
            type="button"
            data-testid="receipt-refund-btn"
            class="flex-1 rounded-xl border border-error/30 px-4 py-2 text-xs font-semibold text-error hover:bg-error/10"
            @click="order && emit('refund', order)"
          >
            Refund &amp; Restock
          </button>
          <button
            type="button"
            class="flex-1 rounded-xl bg-primary px-4 py-2 text-xs font-semibold text-surface"
            @click="emit('close')"
          >
            New Order
          </button>
        </div>
      </div>
    </div>
  </Teleport>
</template>

<style>
@media print {
  body * {
    visibility: hidden;
  }

  .order-receipt-print,
  .order-receipt-print * {
    visibility: visible;
  }

  .order-receipt-print {
    position: absolute;
    inset: 0;
    padding: 12mm;
  }
}
</style>
