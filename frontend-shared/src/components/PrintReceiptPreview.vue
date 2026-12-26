<script setup lang="ts">
import { computed } from 'vue';
import type { PrintPreviewDocument } from '@shared/types/printing';

const props = defineProps<{
  preview: PrintPreviewDocument | null;
  printerName?: string | null;
  status?: string | null;
}>();

const hasItems = computed(() => (props.preview?.items.length ?? 0) > 0);
const hasRows = computed(() => (props.preview?.rows.length ?? 0) > 0);
const hasPayments = computed(() => (props.preview?.payments.length ?? 0) > 0);
const hasMeta = computed(() => (props.preview?.meta.length ?? 0) > 0);
</script>

<template>
  <div
    data-testid="print-receipt-preview"
    class="mx-auto w-full max-w-[340px] rounded-xl border border-dashed border-custom-border bg-white p-4 font-mono text-[11px] leading-relaxed text-black shadow-inner"
  >
    <template v-if="preview">
      <div
        v-if="preview.is_reprint"
        data-testid="preview-reprint-banner"
        class="mb-2 border-y-2 border-black py-1 text-center text-[10px] font-black uppercase tracking-widest"
      >
        CETAK ULANG #{{ preview.copy_number }}<span v-if="preview.reprint_reason"> · {{ preview.reprint_reason }}</span>
      </div>

      <div class="text-center">
        <p class="text-xs font-black uppercase tracking-wider">{{ preview.title }}</p>
        <p v-for="line in preview.header" :key="`header-${line}`" class="text-[10px]">{{ line }}</p>
        <p v-for="line in preview.subtitle" :key="`subtitle-${line}`" class="text-[10px] font-bold">{{ line }}</p>
        <p v-if="printerName" class="mt-1 text-[9px] text-neutral-500">
          {{ printerName }} · {{ preview.chars_per_line }} kolom
        </p>
        <p v-if="status" class="text-[9px] text-neutral-500">Status: {{ status }}</p>
      </div>

      <div v-if="hasMeta" class="my-2 border-t border-dashed border-neutral-400 pt-2">
        <div v-for="line in preview.meta" :key="`${line.label}-${line.value}`" class="flex justify-between gap-2">
          <span class="text-neutral-600">{{ line.label }}</span>
          <span class="text-right font-semibold">{{ line.value }}</span>
        </div>
      </div>

      <div v-if="hasItems" class="my-2 border-t border-dashed border-neutral-400 pt-2">
        <div v-for="(item, index) in preview.items" :key="`${item.name}-${index}`" class="mb-1">
          <div class="flex justify-between gap-2">
            <span class="font-semibold">{{ item.qty }}× {{ item.name }}</span>
            <span v-if="item.amount" class="tabular-nums">{{ item.amount }}</span>
          </div>
          <p v-for="modifier in item.modifiers" :key="modifier" class="pl-2 text-[10px] text-neutral-600">
            + {{ modifier }}
          </p>
          <p v-for="note in item.notes" :key="note" class="pl-2 text-[10px] italic text-neutral-600">
            * {{ note }}
          </p>
        </div>
      </div>

      <div v-if="hasRows" class="my-2 space-y-1 border-t border-dashed border-neutral-400 pt-2">
        <div
          v-for="(row, index) in preview.rows"
          :key="`${row.label}-${index}`"
          class="flex justify-between gap-2"
          :class="{
            'border-t border-neutral-400 pt-1 font-black': row.divider,
            'font-bold': row.emphasis,
          }"
        >
          <span>{{ row.label }}</span>
          <span class="tabular-nums">{{ row.value }}</span>
        </div>
      </div>

      <div v-if="hasPayments" class="my-2 space-y-1 border-t border-dashed border-neutral-400 pt-2">
        <div v-for="(payment, index) in preview.payments" :key="`${payment.label}-${index}`">
          <div class="flex justify-between gap-2 font-semibold">
            <span>{{ payment.label }}</span>
            <span class="tabular-nums">{{ payment.value }}</span>
          </div>
          <p v-if="payment.detail" class="text-[10px] text-neutral-600">{{ payment.detail }}</p>
        </div>
      </div>

      <div v-if="preview.notes.length" class="my-2 border-t border-dashed border-neutral-400 pt-2">
        <p v-for="note in preview.notes" :key="note" class="text-[10px]">{{ note }}</p>
      </div>

      <div v-if="preview.footer.length" class="mt-2 border-t border-dashed border-neutral-400 pt-2 text-center text-[10px]">
        <p v-for="line in preview.footer" :key="line">{{ line }}</p>
      </div>

      <p v-if="preview.open_drawer" class="mt-2 text-center text-[10px] font-bold uppercase">
        [ Buka Laci Kas ]
      </p>
    </template>

    <p v-else class="text-center text-neutral-500">Preview tidak tersedia.</p>
  </div>
</template>
