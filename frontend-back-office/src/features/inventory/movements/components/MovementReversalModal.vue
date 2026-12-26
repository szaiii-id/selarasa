<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue';
import { useModalFocus } from '@shared/composables/useModalFocus';
import type { StockMovement } from '@/features/inventory/types/inventory';
import { getMovementTypeMeta } from '../utils/movementTypeMeta';
import {
  baseUnitCodeOf,
  quantityDisplay,
  unitCodeOf,
} from '../utils/movementDisplay';
import {
  formatApiCurrency,
  formatApiNumber,
  parseApiDecimal,
} from '@/features/inventory/shared/utils/inventoryNumber';

const props = withDefaults(
  defineProps<{
    isOpen: boolean;
    movement: StockMovement | null;
    unitLabels?: Record<number, string>;
    isSubmitting: boolean;
    errors: Record<string, string[]>;
    serverError: string | null;
  }>(),
  { unitLabels: () => ({}) },
);

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'confirm', reason: string): void;
}>();

// ==========================================
// A11Y & FOCUS
// ==========================================
const titleId = useId();
const descriptionId = useId();
const reasonId = useId();
const reasonHelpId = useId();
const reasonErrorId = useId();

const dialogPanel = ref<HTMLElement | null>(null);
const reasonField = ref<HTMLTextAreaElement | null>(null);

useModalFocus(dialogPanel, () => props.isOpen, {
  canClose: () => !props.isSubmitting,
  onClose: () => emit('close'),
});

// ==========================================
// STATE
// ==========================================
const REASON_MIN = 3;
const REASON_MAX = 255;
const reason = ref('');

watch(
  () => [props.isOpen, props.movement?.id] as const,
  ([isOpen]) => {
    if (!isOpen) return;
    reason.value = '';
  },
  { immediate: true },
);

// ==========================================
// DERIVED
// ==========================================
const typeMeta = computed(() =>
  props.movement ? getMovementTypeMeta(props.movement.movement_type) : null,
);

const quantity = computed(() =>
  props.movement ? quantityDisplay(props.movement, props.unitLabels) : null,
);

const baseUnitCode = computed(() =>
  props.movement ? baseUnitCodeOf(props.movement, props.unitLabels) : '',
);

const inputUnitCode = computed(() =>
  unitCodeOf(props.unitLabels, props.movement?.input_unit_id),
);

/** Delta qty yang ditulis baris reversal = kebalikan movement asal. */
const reversedQty = computed<string>(() => {
  const delta = parseApiDecimal(props.movement?.qty_delta ?? null)
    ?? Number(props.movement?.quantity ?? 0);
  const reversed = -delta;
  const formatted = formatApiNumber(reversed);
  return reversed > 0 ? `+${formatted}` : formatted;
});

/** Perubahan nilai persediaan (hanya admin/manager yang bisa reversal). */
const reversedValue = computed<string | null>(() => {
  const delta = parseApiDecimal(props.movement?.value_delta ?? null);
  if (delta === null) return null;
  const reversed = -delta;
  const sign = reversed >= 0 ? '+' : '−';
  return `${sign} ${formatApiCurrency(Math.abs(reversed), 0)}`;
});

const reasonError = computed(() => props.errors.reason?.[0] ?? null);

const localReasonError = computed<string | null>(() => {
  const trimmed = reason.value.trim();
  if (trimmed.length === 0) return null; // jangan marah sebelum submit
  if (trimmed.length < REASON_MIN) return `Alasan minimal ${REASON_MIN} karakter.`;
  if (trimmed.length > REASON_MAX) return `Alasan maksimal ${REASON_MAX} karakter.`;
  return null;
});

const visibleReasonError = computed(() => localReasonError.value ?? reasonError.value);

// ==========================================
// ACTIONS
// ==========================================
const close = (): void => {
  if (props.isSubmitting) return;
  emit('close');
};

const submit = (): void => {
  if (!props.movement || props.isSubmitting) return;

  const trimmed = reason.value.trim();
  if (
    trimmed.length < REASON_MIN ||
    trimmed.length > REASON_MAX ||
    localReasonError.value
  ) {
    nextTick(() => reasonField.value?.focus());
    return;
  }

  emit('confirm', trimmed);
};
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
        v-if="isOpen && movement"
        class="fixed inset-0 z-50 flex items-start sm:items-center justify-center p-3 sm:p-4 bg-black/40 backdrop-blur-sm overflow-y-auto"
        @click.self="close"
      >
        <div
          ref="dialogPanel"
          role="dialog"
          aria-modal="true"
          :aria-labelledby="titleId"
          :aria-describedby="descriptionId"
          tabindex="-1"
          class="w-full max-w-lg bg-white rounded-3xl shadow-2xl overflow-hidden my-3 sm:my-6 outline-none flex flex-col max-h-[90vh]"
        >
          <!-- HEADER -->
          <div class="px-5 sm:px-7 py-5 border-b border-gray-100 flex items-start justify-between gap-3 shrink-0">
            <div class="min-w-0">
              <h2 :id="titleId" class="text-lg font-bold">
                Buat Koreksi / Reversal
              </h2>
              <p :id="descriptionId" class="text-xs text-text-secondary mt-0.5">
                Movement #{{ movement.id }} · {{ movement.raw_material?.name ?? 'Bahan' }}
              </p>
            </div>
            <button
              type="button"
              aria-label="Tutup dialog"
              :disabled="isSubmitting"
              class="outline-none focus-visible:ring-2 focus-visible:ring-primary/40 w-8 h-8 rounded-lg hover:bg-gray-100 text-text-secondary flex items-center justify-center shrink-0 disabled:opacity-50"
              @click="close"
            >
              <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
              </svg>
            </button>
          </div>

          <!-- BODY -->
          <div class="px-5 sm:px-7 py-5 overflow-y-auto space-y-4">
            <!-- Ringkasan movement asal -->
            <section aria-label="Movement asal" class="rounded-2xl border border-gray-200 bg-white/70 p-4">
              <div class="flex items-start justify-between gap-3">
                <div class="min-w-0">
                  <p class="font-bold text-sm">
                    {{ movement.raw_material?.name ?? 'Bahan' }}
                  </p>
                  <p class="text-[11px] text-text-secondary font-mono mt-0.5">
                    {{ movement.raw_material?.sku ?? `ID ${movement.raw_material_id}` }}
                  </p>
                </div>
                <span
                  v-if="typeMeta"
                  class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg text-[10px] font-bold shrink-0"
                  :class="`${typeMeta.bg} ${typeMeta.text}`"
                >
                  {{ typeMeta.label }}
                </span>
              </div>
              <p class="text-xs font-mono font-bold mt-2">
                {{ quantity?.primary }}
                <span v-if="quantity?.secondary" class="text-text-secondary font-medium">
                  {{ quantity?.secondary }}
                </span>
              </p>
              <p v-if="movement.reason" class="text-[11px] text-text-secondary mt-1.5">
                Alasan asal: {{ movement.reason }}
              </p>
            </section>

            <!-- Dampak reversal -->
            <section aria-label="Dampak reversal" class="rounded-2xl border border-warning/30 bg-warning/5 p-4">
              <p class="text-[9px] font-bold uppercase tracking-widest text-warning">
                Dampak Koreksi
              </p>
              <dl class="mt-2 space-y-1.5 text-xs">
                <div class="flex items-start justify-between gap-3">
                  <dt class="text-text-secondary">Qty dibalik</dt>
                  <dd class="font-mono font-bold text-right">
                    {{ reversedQty }} {{ baseUnitCode }}
                  </dd>
                </div>
                <div v-if="reversedValue" class="flex items-start justify-between gap-3">
                  <dt class="text-text-secondary">Nilai persediaan</dt>
                  <dd class="font-mono font-bold text-right">{{ reversedValue }}</dd>
                </div>
                <div
                  v-if="movement.input_qty !== null && movement.input_qty !== undefined"
                  class="flex items-start justify-between gap-3"
                >
                  <dt class="text-text-secondary">Input asal</dt>
                  <dd class="font-mono text-right">
                    {{ formatApiNumber(movement.input_qty) }}
                    {{ inputUnitCode || 'satuan input' }}
                  </dd>
                </div>
              </dl>

              <p class="text-[10px] text-text-secondary mt-3 leading-relaxed">
                Baris asli tidak diubah: sistem menulis baris baru bertipe
                <strong>REVERSAL</strong>. WAC dihitung ulang dari saldo terbaru bila
                sudah ada pergerakan setelah movement ini.
              </p>
              <p class="text-[10px] font-semibold text-error mt-2">
                Reversal tidak bisa dibatalkan. Bila stok saat ini tidak mencukupi,
                permintaan akan ditolak.
              </p>
            </section>

            <!-- Error server -->
            <p
              v-if="serverError"
              role="alert"
              class="p-3 rounded-xl bg-error/5 border border-error/20 text-[11px] font-medium text-error"
            >
              {{ serverError }}
            </p>

            <!-- Alasan -->
            <div>
              <label :for="reasonId" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                Alasan koreksi <span class="text-error" aria-hidden="true">*</span>
              </label>
              <textarea
                :id="reasonId"
                ref="reasonField"
                v-model="reason"
                rows="3"
                :maxlength="REASON_MAX"
                :disabled="isSubmitting"
                :aria-invalid="!!visibleReasonError"
                :aria-describedby="`${reasonHelpId}${visibleReasonError ? ` ${reasonErrorId}` : ''}`"
                placeholder="Jelaskan kenapa movement ini perlu dikoreksi (minimal 3 karakter)"
                class="w-full px-4 py-3 rounded-xl bg-gray-50 border text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30 resize-none disabled:opacity-60"
                :class="visibleReasonError ? 'border-error' : 'border-gray-200'"
              />
              <div class="flex items-start justify-between gap-2 mt-1">
                <p :id="reasonHelpId" class="text-[10px] text-text-disabled">
                  Alasan tersimpan di audit trail ({{ REASON_MIN }}–{{ REASON_MAX }} karakter).
                </p>
                <p class="text-[10px] text-text-disabled font-mono shrink-0" aria-hidden="true">
                  {{ reason.length }}/{{ REASON_MAX }}
                </p>
              </div>
              <p
                v-if="visibleReasonError"
                :id="reasonErrorId"
                class="mt-1 text-[10px] text-error font-medium"
              >
                {{ visibleReasonError }}
              </p>
            </div>
          </div>

          <!-- FOOTER -->
          <div class="px-5 sm:px-7 py-4 bg-gray-50 border-t border-gray-100 flex flex-col-reverse sm:flex-row sm:justify-end gap-2 shrink-0">
            <button
              type="button"
              :disabled="isSubmitting"
              class="px-5 py-2.5 rounded-xl border border-gray-200 text-sm font-semibold hover:bg-white transition disabled:opacity-50 outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
              @click="close"
            >
              Batal
            </button>
            <button
              type="button"
              :disabled="isSubmitting"
              class="px-5 py-2.5 rounded-xl bg-warning text-white text-sm font-bold hover:opacity-90 transition disabled:opacity-60 inline-flex items-center justify-center gap-2 outline-none focus-visible:ring-2 focus-visible:ring-warning/50"
              @click="submit"
            >
              <span
                v-if="isSubmitting"
                class="w-3.5 h-3.5 rounded-full border-2 border-white border-t-transparent animate-spin"
                aria-hidden="true"
              ></span>
              {{ isSubmitting ? 'Memproses...' : 'Konfirmasi Reversal' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
