<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import PrintReceiptPreview from '@shared/components/PrintReceiptPreview.vue';
import { usePrintingStore } from '../stores/printingStore';
import { useDateFormat } from '@/shared/composables/useDateFormat';
import type { PrintJob } from '@shared/types/printing';

const props = defineProps<{
  job: PrintJob;
  canEdit: boolean;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'changed'): void;
}>();

const store = usePrintingStore();
const { formatDateTime } = useDateFormat();

const action = ref<'reprint' | 'open-drawer' | null>(null);
const reason = ref('');
const actionError = ref<string | null>(null);

const REPRINTABLE_DOCUMENT_TYPES = ['receipt', 'kot', 'proforma', 'void', 'shift_report'];

const title = computed(() =>
  action.value === 'reprint' ? 'Cetak Ulang Job' : 'Buka Laci Kas',
);
const canReprint = computed(() => REPRINTABLE_DOCUMENT_TYPES.includes(props.job.document_type));
const canOpenDrawer = computed(
  () => props.job.printer?.connection_type === 'network' && props.job.printer.supports_cash_drawer,
);
const reasonLength = computed(() => reason.value.trim().length);
const isReasonValid = computed(() => reasonLength.value >= 5 && reasonLength.value <= 255);

watch(
  () => props.job.id,
  () => {
    action.value = null;
    reason.value = '';
    actionError.value = null;
    store.resetFeedback();
  },
);

const startAction = (next: 'reprint' | 'open-drawer'): void => {
  action.value = next;
  reason.value = '';
  actionError.value = null;
  store.resetFeedback();
};

const submitAction = async (): Promise<void> => {
  if (!action.value || !props.canEdit || !isReasonValid.value || store.isSaving) return;
  actionError.value = null;

  const created =
    action.value === 'reprint'
      ? await store.reprint(props.job.id, { reason: reason.value.trim() })
      : await store.openDrawer(props.job.id, { reason: reason.value.trim() });

  if (!created) {
    actionError.value = store.errorMessage ?? 'Aksi gagal.';
    return;
  }

  action.value = null;
  reason.value = '';
  emit('changed');
};

const statusLabel = (status: string): string =>
  status === 'printed' ? 'Tercetak' : status === 'failed' ? 'Gagal' : 'Menunggu';
</script>

<template>
  <Teleport to="body">
    <div
      data-testid="print-job-detail"
      class="fixed inset-0 z-50 flex items-center justify-center bg-background/80 p-4 backdrop-blur-sm"
      @click.self="emit('close')"
    >
    <div class="max-h-full w-full max-w-4xl overflow-y-auto rounded-3xl border border-custom-border bg-surface p-6 shadow-2xl">
      <div class="mb-4 flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 class="text-lg font-bold text-text-primary">Detail Print Job #{{ job.id }}</h2>
          <p class="text-xs text-text-secondary">
            {{ job.document_type }} · {{ job.printer_name ?? job.station_name ?? 'Tanpa printer' }} ·
            {{ statusLabel(job.status) }}
          </p>
          <p class="text-[11px] text-text-secondary">
            {{ formatDateTime(job.created_at) }} · {{ job.station_name ?? job.station_key }} ·
            {{ job.byte_length }} byte
          </p>
        </div>
        <button type="button" class="rounded-xl border border-custom-border px-3 py-1.5 text-xs font-semibold" @click="emit('close')">
          Tutup
        </button>
      </div>

      <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_320px]">
        <div class="space-y-4">
          <div class="grid gap-2 rounded-2xl border border-custom-border p-4 text-xs sm:grid-cols-2">
            <p><span class="text-text-secondary">Referensi:</span> {{ job.reference_type ?? '—' }} / {{ job.reference_number ?? job.reference_id ?? '—' }}</p>
            <p><span class="text-text-secondary">Copy:</span> #{{ job.copy_number }}{{ job.is_reprint ? ' (reprint)' : '' }}</p>
            <p><span class="text-text-secondary">Chars:</span> {{ job.chars_per_line }}</p>
            <p><span class="text-text-secondary">Attempts:</span> {{ job.attempts }}</p>
            <p v-if="job.reprint_reason" class="sm:col-span-2"><span class="text-text-secondary">Alasan cetak ulang:</span> {{ job.reprint_reason }}</p>
            <p v-if="job.error_message" class="sm:col-span-2 text-error">
              {{ job.error_code }}: {{ job.error_message }}
            </p>
          </div>

          <div v-if="job.events?.length" data-testid="print-job-events" class="space-y-2">
            <h3 class="text-xs font-bold uppercase tracking-wider text-text-secondary">Event</h3>
            <ul class="space-y-1 rounded-2xl border border-custom-border p-3 text-xs">
              <li v-for="event in job.events" :key="event.id" class="flex justify-between gap-2">
                <span class="font-semibold">{{ event.event_type }}</span>
                <span class="text-text-secondary">{{ formatDateTime(event.created_at) }}</span>
              </li>
            </ul>
          </div>

          <div v-if="canEdit" class="space-y-3 rounded-2xl border border-custom-border p-4">
            <div class="flex flex-wrap gap-2">
              <button
                v-if="canReprint"
                type="button"
                data-testid="job-reprint-btn"
                class="rounded-xl border border-primary/30 px-3 py-2 text-xs font-semibold text-primary"
                @click="startAction('reprint')"
              >
                Cetak Ulang
              </button>
              <button
                type="button"
                data-testid="job-open-drawer-btn"
                class="rounded-xl border border-warning/40 px-3 py-2 text-xs font-semibold text-warning disabled:opacity-40"
                :disabled="!canOpenDrawer"
                @click="startAction('open-drawer')"
              >
                Buka Laci Kas
              </button>
            </div>

            <form v-if="action" data-testid="job-action-form" class="space-y-2" @submit.prevent="submitAction">
              <label class="block text-xs font-semibold">
                {{ title }} — Alasan (5–255 karakter)
                <textarea
                  v-model="reason"
                  data-testid="job-action-reason"
                  rows="2"
                  maxlength="255"
                  class="mt-1 w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm"
                ></textarea>
              </label>
              <p v-if="reasonLength > 0 && !isReasonValid" class="text-xs text-error">
                Alasan harus 5–255 karakter.
              </p>
              <p v-if="actionError || store.errorMessage" role="alert" class="text-xs text-error">
                {{ actionError ?? store.errorMessage }}
              </p>
              <div class="flex gap-2">
                <button
                  type="submit"
                  data-testid="job-action-submit"
                  class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-white disabled:opacity-40"
                  :disabled="!isReasonValid || store.isSaving"
                >
                  {{ store.isSaving ? 'Memproses...' : 'Kirim' }}
                </button>
                <button type="button" class="rounded-xl border border-custom-border px-3 py-2 text-xs" @click="action = null">
                  Batal
                </button>
              </div>
            </form>
          </div>
        </div>

        <PrintReceiptPreview
          :preview="job.preview"
          :printer-name="job.printer_name"
          :status="job.status"
        />
      </div>
    </div>
    </div>
  </Teleport>
</template>
