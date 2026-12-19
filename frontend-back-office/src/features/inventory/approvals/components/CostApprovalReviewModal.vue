<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue';
import { useModalFocus } from '@shared/composables/useModalFocus';
import {
  MOVEMENT_REQUEST_STATUS_META,
  type StockMovementRequest,
} from '../types/approval';
import {
  formatApiCurrency,
  formatApiNumber,
  formatSignedApiPercent,
  parseApiDecimal,
} from '@/features/inventory/shared/utils/inventoryNumber';
import { formatDateTimeID, materialNameOf, unitCodeOf } from '../utils/approvalFormat';

const props = withDefaults(
  defineProps<{
    isOpen: boolean;
    request: StockMovementRequest | null;
    unitLabels?: Record<number, string>;
    thresholdPercent?: number;
    isSubmitting: boolean;
    errors: Record<string, string[]>;
    serverError: string | null;
  }>(),
  { unitLabels: () => ({}), thresholdPercent: 30 },
);

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'approve', payload: { id: number; note: string }): void;
  (e: 'reject', payload: { id: number; note: string }): void;
}>();

// ==========================================
// A11Y & FOCUS
// ==========================================
const titleId = useId();
const descriptionId = useId();
const noteId = useId();
const noteHelpId = useId();
const noteErrorId = useId();

const dialogPanel = ref<HTMLElement | null>(null);
const noteField = ref<HTMLTextAreaElement | null>(null);

useModalFocus(dialogPanel, () => props.isOpen, {
  canClose: () => !props.isSubmitting,
  onClose: () => emit('close'),
});

// ==========================================
// STATE
// ==========================================
const note = ref('');
const intent = ref<'approve' | 'reject' | null>(null);

watch(
  () => [props.isOpen, props.request?.id] as const,
  ([isOpen]) => {
    if (!isOpen) return;
    note.value = '';
    intent.value = null;
  },
  { immediate: true },
);

// ==========================================
// DERIVED
// ==========================================
const isPending = computed(() => props.request?.status === 'pending');
const isHighDeviation = computed(() => {
  const variance = parseApiDecimal(props.request?.variance_percent ?? null);
  return variance !== null && Math.abs(variance) >= props.thresholdPercent;
});

const unitCode = (unitId: number | null | undefined): string =>
  unitCodeOf(props.unitLabels, unitId);

const inputQuantityLabel = computed(() => {
  const request = props.request;
  if (!request) return '—';

  if (request.input_qty !== null && request.input_qty !== '') {
    return `${formatApiNumber(request.input_qty)} ${unitCode(request.input_unit_id)}`.trim();
  }
  if (request.quantity !== null && request.quantity !== '') {
    return `${formatApiNumber(request.quantity)} ${request.raw_material?.unit ?? ''}`.trim();
  }
  return '—';
});

const unitCostLabel = computed(() => {
  const request = props.request;
  if (!request || request.unit_cost === null || request.unit_cost === '') return '—';

  const unit = unitCode(request.input_unit_id);
  return `${formatApiCurrency(request.unit_cost, 2)} / ${unit || 'satuan input'}`;
});

/** HPP per satuan dasar: angka yang sebanding dengan WAC acuan. */
const effectiveUnitCostLabel = computed(() =>
  formatApiCurrency(props.request?.unit_cost_snapshot ?? null, 2),
);

const serverNoteError = computed(() => props.errors.review_note?.[0] ?? null);

const localNoteError = computed<string | null>(() => {
  const trimmed = note.value.trim();

  if (trimmed.length > 1000) return 'Catatan maksimal 1000 karakter.';

  if (intent.value === 'reject' && trimmed.length < 3) {
    return 'Catatan wajib diisi (minimal 3 karakter) untuk menolak pengajuan.';
  }

  if (intent.value === 'approve' && isHighDeviation.value && trimmed.length < 10) {
    return 'Deviasi masih di atas ambang. Isi catatan minimal 10 karakter sebelum menyetujui.';
  }

  return null;
});

const noteError = computed(() => localNoteError.value ?? serverNoteError.value);

const noteHelp = computed(() => {
  if (intent.value === 'reject') {
    return 'Catatan wajib: jelaskan alasan penolakan (3–1000 karakter).';
  }
  if (isHighDeviation.value) {
    return `Deviasi masih di atas ambang ${props.thresholdPercent}%. Catatan minimal 10 karakter diperlukan untuk menyetujui.`;
  }
  return 'Opsional untuk persetujuan. Catatan tersimpan di riwayat review (maks. 1000 karakter).';
});

// ==========================================
// ACTIONS
// ==========================================
const submit = (target: 'approve' | 'reject'): void => {
  intent.value = target;
  if (!props.request || props.isSubmitting) return;

  if (localNoteError.value) {
    nextTick(() => noteField.value?.focus());
    return;
  }

  const payload = { id: props.request.id, note: note.value.trim() };
  if (target === 'approve') emit('approve', payload);
  else emit('reject', payload);
};

const close = (): void => {
  if (props.isSubmitting) return;
  emit('close');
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
        v-if="isOpen"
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
          class="w-full max-w-3xl bg-white rounded-3xl shadow-2xl overflow-hidden my-3 sm:my-6 outline-none flex flex-col max-h-[90vh]"
        >
          <!-- ========================================== -->
          <!-- HEADER                                     -->
          <!-- ========================================== -->
          <div class="px-5 sm:px-7 py-5 border-b border-gray-100 flex items-start justify-between gap-3 shrink-0">
            <div class="min-w-0">
              <h2 :id="titleId" class="text-lg font-bold">
                {{ isPending ? 'Tinjau Pengajuan Biaya' : 'Detail Pengajuan Biaya' }}
              </h2>
              <p :id="descriptionId" class="text-xs text-text-secondary mt-0.5">
                Bandingkan harga input staf dengan WAC acuan sebelum memutuskan.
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

          <!-- ========================================== -->
          <!-- BODY                                       -->
          <!-- ========================================== -->
          <div v-if="request" class="px-5 sm:px-7 py-5 overflow-y-auto space-y-5">
            <!-- Identitas pengajuan -->
            <div class="flex items-start justify-between gap-3 flex-wrap">
              <div class="min-w-0">
                <p class="font-bold text-base">{{ materialNameOf(request) }}</p>
                <p class="text-[11px] text-text-secondary font-mono mt-0.5">
                  {{ request.raw_material?.sku ?? `ID ${request.raw_material_id}` }}
                  <template v-if="request.raw_material?.category">
                    · {{ request.raw_material.category.name }}
                  </template>
                </p>
                <p class="text-[11px] text-text-secondary mt-1">
                  Diajukan oleh
                  <strong class="text-text-primary">{{ request.requested_by?.name ?? 'Staf gudang' }}</strong>
                  pada {{ formatDateTimeID(request.created_at) }}
                </p>
              </div>

              <span
                class="inline-flex items-center px-2.5 py-1 rounded-lg text-[10px] font-bold shrink-0"
                :class="MOVEMENT_REQUEST_STATUS_META[request.status].badgeClass"
              >
                {{ MOVEMENT_REQUEST_STATUS_META[request.status].label }}
              </span>
            </div>

            <!-- Perbandingan biaya -->
            <div class="grid sm:grid-cols-2 gap-3">
              <!-- Input staf -->
              <section aria-label="Input staf" class="rounded-2xl border border-gray-200 bg-white/70 p-4">
                <p class="text-[9px] font-bold uppercase tracking-widest text-text-disabled">
                  Input Staf
                </p>
                <p class="text-xl font-mono font-bold mt-1">{{ inputQuantityLabel }}</p>
                <dl class="mt-2 space-y-1 text-[11px]">
                  <div class="flex justify-between gap-2">
                    <dt class="text-text-secondary">Harga input</dt>
                    <dd class="font-mono font-semibold text-right">{{ unitCostLabel }}</dd>
                  </div>
                  <div class="flex justify-between gap-2">
                    <dt class="text-text-secondary">HPP / satuan dasar</dt>
                    <dd class="font-mono font-semibold text-right">{{ effectiveUnitCostLabel }}</dd>
                  </div>
                  <div v-if="request.gross_total_cost" class="flex justify-between gap-2">
                    <dt class="text-text-secondary">Total nota</dt>
                    <dd class="font-mono text-right">{{ formatApiCurrency(request.gross_total_cost, 2) }}</dd>
                  </div>
                  <div v-if="request.discount_amount" class="flex justify-between gap-2">
                    <dt class="text-text-secondary">Diskon</dt>
                    <dd class="font-mono text-right">− {{ formatApiCurrency(request.discount_amount, 2) }}</dd>
                  </div>
                  <div v-if="request.allocated_extra_cost" class="flex justify-between gap-2">
                    <dt class="text-text-secondary">Biaya tambahan</dt>
                    <dd class="font-mono text-right">+ {{ formatApiCurrency(request.allocated_extra_cost, 2) }}</dd>
                  </div>
                </dl>
              </section>

              <!-- WAC acuan -->
              <section aria-label="WAC acuan" class="rounded-2xl border border-gray-200 bg-white/70 p-4">
                <p class="text-[9px] font-bold uppercase tracking-widest text-text-disabled">
                  WAC Acuan
                </p>
                <p class="text-xl font-mono font-bold mt-1">
                  {{ formatApiCurrency(request.wac_before, 2) }}
                </p>
                <p class="text-[11px] text-text-secondary mt-0.5">
                  per {{ request.raw_material?.unit ?? 'satuan dasar' }}
                </p>
                <p class="text-[10px] text-text-disabled mt-2">
                  Snapshot WAC saat pengajuan dibuat. Approve menghitung ulang dengan saldo terbaru.
                </p>
              </section>

              <!-- Deviasi -->
              <section
                aria-label="Deviasi harga"
                class="rounded-2xl border p-4"
                :class="isHighDeviation ? 'border-warning/40 bg-warning/5' : 'border-gray-200 bg-white/70'"
              >
                <p class="text-[9px] font-bold uppercase tracking-widest text-text-disabled">
                  Deviasi Harga
                </p>
                <p
                  class="text-xl font-mono font-bold mt-1"
                  :class="isHighDeviation ? 'text-error' : 'text-text-primary'"
                >
                  {{ formatSignedApiPercent(request.variance_percent) }}
                </p>
                <p class="text-[11px] text-text-secondary mt-0.5">
                  Ambang aktif {{ thresholdPercent }}%
                </p>
                <p v-if="isHighDeviation" class="text-[10px] font-bold text-error mt-2">
                  Masih di atas ambang — catatan review diperlukan untuk menyetujui.
                </p>
              </section>

              <!-- Alasan staf -->
              <section aria-label="Alasan staf" class="rounded-2xl border border-gray-200 bg-white/70 p-4">
                <p class="text-[9px] font-bold uppercase tracking-widest text-text-disabled">
                  Alasan Staf
                </p>
                <p class="text-xs text-text-primary mt-1 leading-relaxed whitespace-pre-line">
                  {{ request.reason || 'Tidak ada alasan yang dikirim.' }}
                </p>
                <p v-if="request.reference_id" class="text-[10px] text-text-secondary mt-2">
                  Referensi: <span class="font-mono">{{ request.reference_id }}</span>
                </p>
              </section>
            </div>

            <!-- ========================================== -->
            <!-- HASIL REVIEW (sudah diputuskan)            -->
            <!-- ========================================== -->
            <section
              v-if="!isPending"
              aria-label="Hasil review"
              class="rounded-2xl border border-gray-200 bg-white/70 p-4 space-y-1.5"
            >
              <p class="text-[9px] font-bold uppercase tracking-widest text-text-disabled">
                Hasil Review
              </p>
              <p class="text-xs">
                Diputuskan oleh
                <strong>{{ request.reviewed_by?.name ?? 'Reviewer' }}</strong>
                pada {{ formatDateTimeID(request.reviewed_at) }}
              </p>
              <p class="text-xs text-text-secondary">
                Catatan: {{ request.review_note || '—' }}
              </p>
              <router-link
                v-if="request.resulting_movement_id"
                :to="{
                  name: 'InventoryStockMovements',
                  query: { raw_material_id: request.raw_material_id },
                }"
                class="inline-flex items-center gap-1 text-[11px] font-bold text-primary hover:underline mt-1"
              >
                Lihat movement #{{ request.resulting_movement_id }}
                <svg class="w-3 h-3" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
                </svg>
              </router-link>
            </section>

            <!-- ========================================== -->
            <!-- FORM REVIEW (masih menunggu)              -->
            <!-- ========================================== -->
            <section v-else aria-label="Catatan review" class="space-y-1.5">
              <label :for="noteId" class="text-xs font-bold text-text-primary">
                Catatan Review
              </label>
              <textarea
                :id="noteId"
                ref="noteField"
                v-model="note"
                rows="3"
                :maxlength="1000"
                :aria-describedby="`${noteHelpId}${noteError ? ` ${noteErrorId}` : ''}`"
                :aria-invalid="noteError ? 'true' : 'false'"
                :disabled="isSubmitting"
                class="w-full px-3.5 py-2.5 rounded-xl border bg-white text-xs outline-none transition focus-visible:ring-2 focus-visible:ring-primary/40 disabled:opacity-60"
                :class="noteError ? 'border-error/50' : 'border-gray-200'"
                placeholder="Tulis alasan persetujuan atau penolakan..."
              ></textarea>
              <div class="flex items-start justify-between gap-3">
                <p :id="noteHelpId" class="text-[10px] text-text-secondary">
                  {{ noteHelp }}
                </p>
                <p class="text-[10px] text-text-disabled shrink-0">{{ note.length }}/1000</p>
              </div>
              <p
                v-if="noteError"
                :id="noteErrorId"
                role="alert"
                class="text-[10px] font-semibold text-error"
              >
                {{ noteError }}
              </p>
              <p
                v-if="serverError"
                role="alert"
                class="text-[11px] font-medium text-error p-2.5 rounded-lg bg-error/5 border border-error/20"
              >
                {{ serverError }}
              </p>
            </section>
          </div>

          <!-- ========================================== -->
          <!-- FOOTER                                     -->
          <!-- ========================================== -->
          <div
            v-if="request"
            class="px-5 sm:px-7 py-4 border-t border-gray-100 bg-white/60 flex items-center justify-end gap-2 shrink-0"
          >
            <template v-if="isPending">
              <button
                type="button"
                :disabled="isSubmitting"
                class="px-4 py-2.5 rounded-xl border border-error/30 text-error text-xs font-bold hover:bg-error/5 transition inline-flex items-center gap-1.5 disabled:opacity-60 disabled:cursor-not-allowed"
                @click="submit('reject')"
              >
                <span
                  v-if="isSubmitting && intent === 'reject'"
                  class="w-3 h-3 rounded-full border-2 border-error border-t-transparent animate-spin"
                  aria-hidden="true"
                ></span>
                Tolak
              </button>
              <button
                type="button"
                :disabled="isSubmitting"
                class="px-4 py-2.5 rounded-xl bg-primary text-white text-xs font-bold shadow hover:opacity-90 transition inline-flex items-center gap-1.5 disabled:opacity-60 disabled:cursor-not-allowed"
                @click="submit('approve')"
              >
                <span
                  v-if="isSubmitting && intent === 'approve'"
                  class="w-3 h-3 rounded-full border-2 border-white border-t-transparent animate-spin"
                  aria-hidden="true"
                ></span>
                Setujui
              </button>
            </template>
            <button
              v-else
              type="button"
              class="px-4 py-2.5 rounded-xl bg-white border border-gray-200 text-text-primary text-xs font-bold hover:bg-gray-50 transition"
              @click="close"
            >
              Tutup
            </button>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
