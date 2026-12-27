<script setup lang="ts">
import { computed, ref, useId } from 'vue';
import { RouterLink } from 'vue-router';
import { useModalFocus } from '@shared/composables/useModalFocus';
import type { StockMovement, MovementType } from '@/features/inventory/types/inventory';
import { getMovementTypeMeta } from '../utils/movementTypeMeta';
import { costSourceBadgeClass, costSourceLabel } from '../utils/costSourceMeta';
import {
  baseUnitCodeOf,
  goodsReceiptIdOf,
  quantityDisplay,
  signedApiNumber,
  toneClass,
  unitCodeOf,
} from '../utils/movementDisplay';
import {
  formatApiCurrency,
  formatApiNumber,
} from '@/features/inventory/shared/utils/inventoryNumber';

const props = withDefaults(
  defineProps<{
    isOpen: boolean;
    movement: StockMovement | null;
    unitLabels?: Record<number, string>;
    canReverse?: boolean;
  }>(),
  { unitLabels: () => ({}), canReverse: false },
);

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'reverse', movement: StockMovement): void;
  (e: 'focus-movement', payload: { id: number; rawMaterialId: number | null }): void;
}>();

// ==========================================
// A11Y & FOCUS
// ==========================================
const titleId = useId();
const dialogPanel = ref<HTMLElement | null>(null);

useModalFocus(dialogPanel, () => props.isOpen, {
  onClose: () => emit('close'),
});

// ==========================================
// FORMATTING HELPERS
// ==========================================
const formatDateTime = (date: string | null): { date: string; time: string } => {
  if (!date) return { date: '-', time: '' };
  const parsed = new Date(date);
  if (isNaN(parsed.getTime())) return { date: '-', time: '' };

  return {
    date: parsed.toLocaleDateString('id-ID', {
      day: '2-digit',
      month: 'long',
      year: 'numeric',
    }),
    time: parsed.toLocaleTimeString('id-ID', {
      hour: '2-digit',
      minute: '2-digit',
      second: '2-digit',
    }),
  };
};

const quantity = computed(() =>
  props.movement ? quantityDisplay(props.movement, props.unitLabels) : null,
);

const baseUnitCode = computed(() =>
  props.movement ? baseUnitCodeOf(props.movement, props.unitLabels) : '',
);

const inputUnitCode = computed(() =>
  unitCodeOf(props.unitLabels, props.movement?.input_unit_id),
);

const NON_REVERSIBLE_TYPES: MovementType[] = [
  'REVERSAL',
  'REFUND_RESTOCK',
  'TRANSFER_OUT',
  'TRANSFER_IN',
  'TRANSFER_RETURN',
];

const canReverseThis = computed(
  () =>
    props.canReverse &&
    props.movement !== null &&
    !NON_REVERSIBLE_TYPES.includes(props.movement.movement_type) &&
    !props.movement.reversed_by_movement_id &&
    goodsReceiptIdOf(props.movement) === null,
);

const goodsReceiptLinkId = computed(() =>
  props.movement ? goodsReceiptIdOf(props.movement) : null,
);

const focusLinked = (
  id: number | null | undefined,
  rawMaterialId: number | null | undefined,
): void => {
  if (!id) return;
  emit('focus-movement', { id, rawMaterialId: rawMaterialId ?? null });
};

const getUserInitials = (name: string | null | undefined): string => {
  if (!name) return '??';
  const words = name.trim().split(/\s+/);
  const first = words[0]?.charAt(0) || '';
  const second = words[1]?.charAt(0) || '';
  return (first + second).toUpperCase() || '??';
};

// ==========================================
// COMPUTED
// ==========================================
const typeMeta = computed(() => {
  if (!props.movement) return null;
  return getTypeMeta(props.movement.movement_type);
});

const getTypeMeta = (type: MovementType) => {
  switch (type) {
    case 'IN':
      return {
        label: 'Stock In',
        shortLabel: 'IN',
        description: 'Material received into warehouse',
        bg: 'bg-success/10',
        text: 'text-success',
        border: 'border-success/20',
        arrow: 'M19 14l-7 7m0 0l-7-7m7 7V3',
      };
    case 'OUT':
      return {
        label: 'Stock Out',
        shortLabel: 'OUT',
        description: 'Material issued from warehouse',
        bg: 'bg-error/10',
        text: 'text-error',
        border: 'border-error/20',
        arrow: 'M5 10l7-7m0 0l7 7m-7-7v18',
      };
    case 'ADJUSTMENT':
      return {
        label: 'Adjustment',
        shortLabel: 'ADJ',
        description: 'Manual correction after stock opname',
        bg: 'bg-warning/10',
        text: 'text-warning',
        border: 'border-warning/20',
        arrow: 'M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4',
      };
    default: {
      const meta = getMovementTypeMeta(type);
      return {
        label: meta.title,
        shortLabel: meta.label,
        description: meta.description,
        bg: meta.bg,
        text: meta.text,
        border: meta.border,
        arrow: meta.arrow,
      };
    }
  }
};

const quantityClass = computed(() =>
  quantity.value ? toneClass(quantity.value.tone) : '',
);

const createdAt = computed(() =>
  formatDateTime(props.movement?.created_at ?? null)
);
</script>

<template>
  <Teleport to="body">
    <Transition
      enter-active-class="transition duration-200"
      enter-from-class="opacity-0"
      enter-to-class="opacity-100"
      leave-active-class="transition duration-150"
      leave-from-class="opacity-100"
      leave-to-class="opacity-0"
    >
      <div
        v-if="isOpen && movement && typeMeta"
        class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/40 backdrop-blur-sm overflow-y-auto"
        @click.self="$emit('close')"
      >
        <div
          ref="dialogPanel"
          role="dialog"
          aria-modal="true"
          :aria-labelledby="titleId"
          tabindex="-1"
          class="w-full max-w-lg bg-white rounded-3xl shadow-2xl overflow-hidden my-8 outline-none"
        >

          <!-- ========================================== -->
          <!-- HEADER                                     -->
          <!-- ========================================== -->
          <div class="px-6 py-5 border-b border-gray-100 flex items-start justify-between">
            <div class="flex items-center gap-3 min-w-0">
              <div
                class="w-12 h-12 rounded-2xl flex items-center justify-center shrink-0"
                :class="`${typeMeta.bg} ${typeMeta.text}`"
              >
                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" :d="typeMeta.arrow" />
                </svg>
              </div>
              <div class="min-w-0">
                <h3 :id="titleId" class="text-lg font-bold">{{ typeMeta.label }}</h3>
                <p class="text-[10px] text-text-secondary mt-0.5">
                  Movement #{{ movement.id }}
                </p>
              </div>
            </div>
            <button aria-label="Close dialog"
              @click="$emit('close')"
              class="outline-none focus-visible:ring-2 focus-visible:ring-primary/40 w-8 h-8 rounded-lg hover:bg-gray-100 text-text-secondary flex items-center justify-center shrink-0 ml-2"
            >
              <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
              </svg>
            </button>
          </div>

          <!-- ========================================== -->
          <!-- BODY                                       -->
          <!-- ========================================== -->
          <div class="px-6 py-5 space-y-5 max-h-[70vh] overflow-y-auto">

            <!-- Material Info -->
            <div class="p-4 rounded-2xl bg-gray-50 border border-gray-100">
              <p class="text-[10px] font-bold uppercase tracking-widest text-text-disabled mb-2">
                Material
              </p>
              <p class="text-sm font-bold">
                {{ movement.raw_material?.name || 'Unknown Material' }}
              </p>
              <p class="text-[10px] text-text-secondary font-mono mt-0.5">
                {{ movement.raw_material?.sku || '—' }}
                <template v-if="movement.raw_material?.category">
                  · {{ movement.raw_material.category.name }}
                </template>
              </p>
            </div>

            <!-- Quantity Highlight -->
            <div
              class="p-4 rounded-2xl border-2 text-center"
              :class="`${typeMeta.bg} ${typeMeta.border}`"
            >
              <p class="text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-1">
                Quantity
              </p>
              <p class="text-3xl font-mono font-extrabold" :class="quantityClass">
                {{ quantity?.primary }}
                <span v-if="quantity?.unit" class="text-base font-medium text-text-secondary ml-1">
                  {{ quantity.unit }}
                </span>
              </p>
              <p
                v-if="quantity?.secondary"
                class="text-xs font-mono font-semibold text-text-secondary mt-1"
              >
                {{ quantity.secondary }}
              </p>
              <p class="text-[11px] mt-1.5 text-text-secondary">
                {{ typeMeta.description }}
              </p>
            </div>

            <!-- Audit links (koreksi / reversal) -->
            <div
              v-if="movement.reversed_by_movement_id || movement.reference_movement_id"
              class="flex flex-wrap items-center gap-2"
            >
              <button
                v-if="movement.reversed_by_movement_id"
                type="button"
                class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-info/10 text-info text-[11px] font-bold hover:bg-info/20 transition outline-none focus-visible:ring-2 focus-visible:ring-info/40"
                @click="focusLinked(movement.reversed_by_movement_id, movement.raw_material_id ?? movement.raw_material?.id)"
              >
                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M13.828 10.172a4 4 0 010 5.656l-4 4a4 4 0 01-5.656-5.656l1.5-1.5m5.656-5.656l1.5-1.5a4 4 0 015.656 5.656l-4 4a4 4 0 01-5.656 0" />
                </svg>
                Telah Dikoreksi · REVERSAL #{{ movement.reversed_by_movement_id }}
              </button>

              <button
                v-if="movement.reference_movement_id"
                type="button"
                class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-text-disabled/10 text-text-secondary text-[11px] font-bold hover:bg-text-disabled/20 transition outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
                @click="focusLinked(movement.reference_movement_id, movement.raw_material_id ?? movement.raw_material?.id)"
              >
                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M3 10h10a5 5 0 015 5v2m0 0l-3-3m3 3l3-3" />
                </svg>
                Membalik movement #{{ movement.reference_movement_id }}
              </button>
            </div>

            <!-- Ledger & biaya -->
            <div class="p-4 rounded-2xl bg-white border border-gray-100">
              <p class="text-[10px] font-bold uppercase tracking-widest text-text-disabled mb-3">
                Ledger &amp; Biaya
              </p>
              <dl class="grid grid-cols-1 sm:grid-cols-2 gap-x-4 gap-y-2.5 text-xs">
                <div>
                  <dt class="text-[10px] text-text-secondary">Qty input</dt>
                  <dd class="font-mono font-semibold mt-0.5">
                    <template v-if="movement.input_qty !== null && movement.input_qty !== undefined">
                      {{ formatApiNumber(movement.input_qty) }}
                      {{ inputUnitCode || 'satuan input' }}
                    </template>
                    <template v-else>—</template>
                  </dd>
                </div>
                <div>
                  <dt class="text-[10px] text-text-secondary">Qty delta (satuan dasar)</dt>
                  <dd class="font-mono font-semibold mt-0.5">
                    {{ signedApiNumber(movement.qty_delta) }}
                    {{ baseUnitCode }}
                  </dd>
                </div>
                <div v-if="movement.cost_source !== null && movement.cost_source !== undefined">
                  <dt class="text-[10px] text-text-secondary">Sumber biaya</dt>
                  <dd class="mt-0.5">
                    <span
                      class="inline-flex px-2 py-0.5 rounded-md text-[10px] font-bold"
                      :class="costSourceBadgeClass(movement.cost_source)"
                    >
                      {{ costSourceLabel(movement.cost_source) }}
                    </span>
                  </dd>
                </div>
                <div v-if="movement.net_total_cost !== null && movement.net_total_cost !== undefined">
                  <dt class="text-[10px] text-text-secondary">Total biaya bersih</dt>
                  <dd class="font-mono font-semibold mt-0.5">
                    {{ formatApiCurrency(movement.net_total_cost, 2) }}
                  </dd>
                </div>
                <div v-if="movement.wac_before !== null && movement.wac_before !== undefined">
                  <dt class="text-[10px] text-text-secondary">WAC sebelum → sesudah</dt>
                  <dd class="font-mono font-semibold mt-0.5">
                    {{ formatApiCurrency(movement.wac_before, 2) }}
                    <span aria-hidden="true">→</span>
                    <span class="sr-only">menjadi</span>
                    {{ formatApiCurrency(movement.wac_after, 2) }}
                  </dd>
                </div>
                <div v-if="movement.value_after !== null && movement.value_after !== undefined">
                  <dt class="text-[10px] text-text-secondary">Nilai persediaan sesudah</dt>
                  <dd class="font-mono font-semibold mt-0.5">
                    {{ formatApiCurrency(movement.value_after, 2) }}
                  </dd>
                </div>
              </dl>
            </div>

            <!-- Balance Flow -->
            <div class="p-4 rounded-2xl bg-white border border-gray-100">
              <p class="text-[10px] font-bold uppercase tracking-widest text-text-disabled mb-3">
                Balance Flow
              </p>
              <div class="flex items-center justify-between gap-4">
                <!-- Before -->
                <div class="flex-1 text-center">
                  <p class="text-[10px] uppercase tracking-widest text-text-disabled mb-1">
                    Before
                  </p>
                  <p class="text-lg font-mono font-bold text-text-secondary">
                    {{ Number(movement.balance_before).toFixed(2) }}
                  </p>
                </div>

                <!-- Arrow -->
                <div class="shrink-0">
                  <svg class="w-5 h-5 text-primary" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
                  </svg>
                </div>

                <!-- After -->
                <div class="flex-1 text-center">
                  <p class="text-[10px] uppercase tracking-widest text-text-disabled mb-1">
                    After
                  </p>
                  <p
                    class="text-lg font-mono font-bold"
                    :class="Number(movement.balance_after) === 0 ? 'text-error' : 'text-text-primary'"
                  >
                    {{ Number(movement.balance_after).toFixed(2) }}
                  </p>
                </div>
              </div>
            </div>

            <!-- Reason -->
            <div>
              <p class="text-[10px] font-bold uppercase tracking-widest text-text-disabled mb-1.5">
                Reason
              </p>
              <p class="text-sm leading-relaxed">
                {{ movement.reason }}
              </p>
            </div>

            <!-- Reference ID (only if present) -->
            <div v-if="movement.reference_id">
              <p class="text-[10px] font-bold uppercase tracking-widest text-text-disabled mb-1.5">
                Reference ID
              </p>
              <p class="text-sm font-mono font-semibold">
                {{ movement.reference_id }}
              </p>
              <p v-if="goodsReceiptLinkId !== null" class="mt-2 text-[11px] text-info">
                Movement pembelian dikoreksi melalui alur Penerimaan Barang, bukan reversal manual.
              </p>
            </div>

            <!-- Performed By -->
            <div class="pt-4 border-t border-gray-100">
              <p class="text-[10px] font-bold uppercase tracking-widest text-text-disabled mb-2">
                Performed By
              </p>
              <div class="flex items-center gap-3">
                <template v-if="movement.user">
                  <div class="w-10 h-10 rounded-xl bg-primary/10 text-primary flex items-center justify-center text-xs font-bold shrink-0">
                    {{ getUserInitials(movement.user.name) }}
                  </div>
                  <div>
                    <p class="text-sm font-bold">{{ movement.user.name }}</p>
                    <p class="text-[10px] text-text-secondary uppercase tracking-widest">
                      {{ movement.user.role }}
                    </p>
                  </div>
                </template>
                <template v-else>
                  <div class="w-10 h-10 rounded-xl bg-info/10 text-info flex items-center justify-center shrink-0">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z" />
                      <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                    </svg>
                  </div>
                  <div>
                    <p class="text-sm font-bold">System</p>
                    <p class="text-[10px] text-text-secondary uppercase tracking-widest">
                      Automated (POS)
                    </p>
                  </div>
                </template>
              </div>
            </div>

            <!-- Timestamp -->
            <div class="pt-4 border-t border-gray-100">
              <p class="text-[10px] font-bold uppercase tracking-widest text-text-disabled mb-2">
                Recorded At
              </p>
              <p class="text-sm font-semibold">
                {{ createdAt.date }}
              </p>
              <p class="text-xs text-text-secondary mt-0.5">
                {{ createdAt.time }} WIB
              </p>
            </div>

            <!-- Immutability Notice -->
            <div class="p-3 rounded-xl bg-info/5 border border-info/20 text-[11px] text-info flex gap-2">
              <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
              </svg>
              <span>
                This record is part of the immutable audit trail. It cannot be edited or deleted.
                If a correction is needed, create a new <strong>ADJUSTMENT</strong> movement.
              </span>
            </div>

          </div>

          <!-- ========================================== -->
          <!-- FOOTER                                     -->
          <!-- ========================================== -->
          <div class="px-6 py-4 bg-gray-50 border-t border-gray-100 flex flex-wrap justify-end gap-2">
            <RouterLink
              v-if="goodsReceiptLinkId !== null"
              :to="{ name: 'PurchasingGoodsReceiptDetail', params: { id: goodsReceiptLinkId } }"
              data-testid="movement-detail-goods-receipt-link"
              class="px-5 py-2.5 rounded-xl bg-primary text-surface text-sm font-bold hover:opacity-90 transition inline-flex items-center gap-2"
            >
              Buka Penerimaan Barang
            </RouterLink>
            <button
              v-if="canReverseThis"
              @click="emit('reverse', movement)"
              class="px-5 py-2.5 rounded-xl bg-warning text-white text-sm font-bold hover:opacity-90 transition outline-none focus-visible:ring-2 focus-visible:ring-warning/40 inline-flex items-center gap-2"
            >
              <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M3 10h10a5 5 0 015 5v2m0 0l-3-3m3 3l3-3" />
              </svg>
              Buat Koreksi / Reversal
            </button>
            <button
              @click="$emit('close')"
              class="px-5 py-2.5 rounded-xl border border-gray-200 text-sm font-semibold hover:bg-white transition"
            >
              Close
            </button>
          </div>

        </div>
      </div>
    </Transition>
  </Teleport>
</template>