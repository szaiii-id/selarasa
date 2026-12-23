<script setup lang="ts">
import { computed } from 'vue';
import { formatRupiah, toMinorUnits } from '@shared/utils/money';
import type { OpenBill } from '@shared/types/dining';

const props = defineProps<{ bill: OpenBill | null }>();

const firedItems = computed(
  () => props.bill?.items.filter((item) => item.status === 'fired') ?? [],
);

const subtotalMinor = computed(() =>
  firedItems.value.reduce((sum, item) => sum + toMinorUnits(item.line_subtotal), 0n),
);
</script>

<template>
  <div v-if="bill" class="proforma-print mx-auto max-w-sm text-[11px] leading-tight">
    <div class="text-center">
      <p class="text-sm font-black uppercase tracking-widest">Bill Sementara</p>
      <p class="mt-1 rounded border-2 border-black px-2 py-1 text-[10px] font-black">BUKAN BUKTI PEMBAYARAN</p>
      <p class="mt-1">{{ bill.bill_number }}</p>
      <p>{{ bill.dining_table?.name ?? 'Hold / Takeaway' }} · {{ bill.channel.name }}</p>
      <p v-if="bill.guest_label">{{ bill.guest_label }}</p>
      <p>{{ new Date(bill.opened_at).toLocaleString('id-ID') }}</p>
    </div>

    <div class="my-2 border-t border-dashed border-black" />

    <ul class="space-y-1">
      <li v-for="item in firedItems" :key="item.id">
        <div class="flex justify-between gap-2">
          <span>{{ item.quantity }}× {{ item.product_name }} · {{ item.variant_name }}</span>
          <span class="tabular-nums">{{ formatRupiah(toMinorUnits(item.line_subtotal)) }}</span>
        </div>
        <p v-if="item.modifiers.length" class="pl-2 text-[10px]">
          + {{ item.modifiers.map((modifier) => modifier.option_name).join(', ') }}
        </p>
      </li>
    </ul>

    <div class="my-2 border-t border-dashed border-black" />

    <div class="flex justify-between font-bold">
      <span>Subtotal</span>
      <span class="tabular-nums">{{ formatRupiah(subtotalMinor) }}</span>
    </div>
    <p class="mt-1 text-[10px]">
      Pajak &amp; service charge dihitung pada billing final (rate terkunci saat bill dibuka).
    </p>
  </div>
</template>

<style>
@media print {
  body * {
    visibility: hidden;
  }

  .proforma-print,
  .proforma-print * {
    visibility: visible;
  }

  .proforma-print {
    position: absolute;
    inset: 0;
    padding: 8mm;
  }
}
</style>
