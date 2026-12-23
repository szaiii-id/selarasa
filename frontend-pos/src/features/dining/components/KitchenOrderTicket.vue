<script setup lang="ts">
import type { OpenBillKotTicket } from '@shared/types/dining';

defineProps<{ ticket: OpenBillKotTicket | null }>();
</script>

<template>
  <div v-if="ticket" class="kot-print-print mx-auto max-w-xs text-[11px] leading-tight">
    <div class="text-center">
      <p class="text-sm font-black uppercase tracking-widest">Tiket Dapur</p>
      <p>{{ ticket.bill_number }}</p>
      <p>Ronde {{ ticket.round_no }} · {{ ticket.table_label ?? 'Hold / Takeaway' }}</p>
      <p>{{ ticket.channel_name }} · Kasir {{ ticket.cashier_username }}</p>
    </div>

    <div class="my-2 border-t border-dashed border-black" />

    <ul class="space-y-2">
      <li v-for="item in ticket.items" :key="item.item_id">
        <p class="font-bold">{{ item.quantity }}× {{ item.product_name }} · {{ item.variant_name }}</p>
        <p v-if="item.modifiers.length" class="pl-2">+ {{ item.modifiers.join(', ') }}</p>
        <p v-if="item.notes" class="pl-2 italic">{{ item.notes }}</p>
      </li>
    </ul>

    <div class="my-2 border-t border-dashed border-black" />
    <p class="text-center text-[10px]">Tanpa harga · dokumen dapur</p>
  </div>
</template>

<style>
@media print {
  body * {
    visibility: hidden;
  }

  .kot-print-print,
  .kot-print-print * {
    visibility: visible;
  }

  .kot-print-print {
    position: absolute;
    inset: 0;
    padding: 8mm;
  }
}
</style>
