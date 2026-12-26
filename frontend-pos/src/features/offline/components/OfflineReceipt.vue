<script setup lang="ts">
import { computed, ref } from 'vue';
import { formatRupiah, toMinorUnits } from '@shared/utils/money';
import { useModalFocus } from '@shared/composables/useModalFocus';
import type { OfflineOutboxOrder } from '../types';

const props = defineProps<{
  isOpen: boolean;
  order: OfflineOutboxOrder | null;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
}>();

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

const totalPaid = computed(() => {
  if (props.order === null) return '0.00';
  const grand = toMinorUnits(props.order.grand_total);
  const rounding = toMinorUnits(props.order.rounding_amount);

  return formatRupiah(grand + rounding);
});

const changeAmount = (order: OfflineOutboxOrder): string => {
  const cash = order.payments.find((payment) => payment.payment_method === 'cash');
  if (cash === undefined) return '0.00';
  const received = toMinorUnits(cash.cash_received ?? '0');
  const paid = toMinorUnits(cash.amount);

  return formatRupiah(received > paid ? received - paid : 0n);
};
</script>

<template>
  <Teleport to="body">
    <div
      v-if="isOpen && order"
      class="fixed inset-0 z-[170] flex items-center justify-center bg-black/40 p-4 backdrop-blur-sm"
      @click.self="emit('close')"
    >
      <div
        ref="panel"
        data-testid="offline-receipt"
        role="dialog"
        aria-modal="true"
        aria-labelledby="offline-receipt-title"
        tabindex="-1"
        class="max-h-full w-full max-w-sm overflow-y-auto rounded-2xl bg-surface p-6 shadow-2xl outline-none"
      >
        <div class="offline-receipt-print">
          <div class="text-center">
            <h2 id="offline-receipt-title" class="text-sm font-black uppercase tracking-widest">SelaRasa</h2>
            <p
              data-testid="offline-receipt-banner"
              class="mt-2 rounded-lg border border-warning/40 bg-warning/10 px-2 py-1 text-[10px] font-black uppercase tracking-wider text-warning"
            >
              STRUK OFFLINE — MENUNGGU SINKRONISASI
            </p>
            <p class="mt-2 text-xs font-bold" data-testid="offline-ref-number">{{ order.offline_ref_number }}</p>
            <p class="text-[10px] text-text-secondary">{{ formatDateTime(order.occurred_at) }}</p>
            <p class="text-[10px] text-text-secondary">{{ order.channel_name }} · menunggu sync</p>
          </div>

          <div class="my-4 border-t border-dashed border-custom-border" />

          <ul class="space-y-2 text-[11px]">
            <li v-for="(item, index) in order.items" :key="index">
              <div class="flex justify-between gap-2">
                <span class="font-semibold">
                  {{ item.product_name }} · {{ item.variant_name }} × {{ item.quantity }}
                </span>
                <span class="tabular-nums">{{ formatRupiah(toMinorUnits(item.line_subtotal)) }}</span>
              </div>
              <p v-if="item.modifiers.length" class="pl-2 text-[10px] text-text-secondary">
                + {{ item.modifiers.map((modifier) => modifier.option_name).join(', ') }}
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
              <span class="text-text-secondary">Pembulatan tunai</span>
              <span class="tabular-nums">{{ formatRupiah(toMinorUnits(order.rounding_amount)) }}</span>
            </div>
            <div class="flex justify-between border-t border-custom-border pt-2 text-sm font-black">
              <span>Total</span>
              <span class="tabular-nums">{{ formatRupiah(toMinorUnits(order.grand_total)) }}</span>
            </div>
          </div>

          <div class="mt-3 space-y-2 text-[11px]">
            <div v-for="(payment, index) in order.payments" :key="index" class="space-y-0.5">
              <div class="flex justify-between font-semibold">
                <span class="uppercase">{{ payment.payment_method.replace('_', ' ') }}</span>
                <span class="tabular-nums">{{ formatRupiah(toMinorUnits(payment.amount)) }}</span>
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
                  {{ changeAmount(order) }}
                </span>
              </div>
            </div>

            <div v-if="order.rounding_amount !== '0.00'" class="flex justify-between font-semibold">
              <span>Pembulatan Tunai</span>
              <span class="tabular-nums">{{ formatRupiah(toMinorUnits(order.rounding_amount)) }}</span>
            </div>
            <div class="flex justify-between border-t border-custom-border pt-1 font-black">
              <span>Total Dibayar</span>
              <span class="tabular-nums">{{ totalPaid }}</span>
            </div>
          </div>

          <p class="mt-5 text-center text-[10px] text-text-secondary">
            Struk ini sah sebagai bukti pembayaran offline.<br />
            Nomor order resmi akan diterbitkan setelah sinkronisasi.
          </p>
        </div>

        <div class="mt-5 flex gap-2 print:hidden">
          <button
            type="button"
            data-testid="offline-receipt-print"
            class="flex-1 rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold hover:bg-white/60"
            @click="print"
          >
            Cetak Struk
          </button>
          <button
            type="button"
            data-testid="offline-receipt-close"
            class="flex-1 rounded-xl bg-primary px-4 py-2 text-xs font-semibold text-surface"
            @click="emit('close')"
          >
            Tutup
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

  .offline-receipt-print,
  .offline-receipt-print * {
    visibility: visible;
  }

  .offline-receipt-print {
    position: absolute;
    inset: 0;
    width: 80mm;
    max-width: 80mm;
    padding: 2mm;
    font-size: 10px;
  }

  @page {
    size: 80mm auto;
    margin: 2mm;
  }
}
</style>
