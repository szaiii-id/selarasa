<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import PrintReceiptPreview from '@shared/components/PrintReceiptPreview.vue';
import { usePrintingStore } from '../stores/printingStore';
import { usePrintService } from '../services/printService';
import { useAuthStore } from '@/shared/stores/authStore';
import type { PrintJob } from '@shared/types/printing';

const props = defineProps<{ isOpen: boolean }>();
const emit = defineEmits<{ (e: 'close'): void }>();

const store = usePrintingStore();
const service = usePrintService();
const authStore = useAuthStore();

const selected = ref<PrintJob | null>(null);
const action = ref<'reprint' | 'open-drawer' | null>(null);
const reason = ref('');
const approvalUsername = ref('');
const approvalPin = ref('');
const actionError = ref<string | null>(null);

const isCashier = computed(() => authStore.user?.role === 'cashier');
const requiresPin = computed(() => {
  if (!isCashier.value) return false;
  if (action.value === 'open-drawer') return true;
  return action.value === 'reprint' && (store.config?.require_pin_for_reprint ?? true);
});
const reasonValid = computed(() => {
  const length = reason.value.trim().length;
  return length >= 5 && length <= 255;
});
const pinValid = computed(
  () => !requiresPin.value || (approvalUsername.value.trim().length > 0 && /^[0-9]{6}$/.test(approvalPin.value)),
);
const canSubmit = computed(() => !!selected.value && !!action.value && reasonValid.value && pinValid.value);

watch(
  () => props.isOpen,
  (isOpen) => {
    if (!isOpen) return;
    action.value = null;
    actionError.value = null;
    if (!selected.value && store.recentJobs.length > 0) {
      selected.value = store.recentJobs[0]!;
    }
  },
  { immediate: true },
);

watch(
  () => store.recentJobs,
  (jobs) => {
    if (!selected.value && jobs.length > 0) selected.value = jobs[0]!;
    else if (selected.value) {
      const updated = jobs.find((job) => job.id === selected.value?.id);
      if (updated) selected.value = updated;
    }
  },
  { deep: true },
);

const selectJob = (job: PrintJob): void => {
  selected.value = job;
  action.value = null;
  actionError.value = null;
};

const startAction = (next: 'reprint' | 'open-drawer'): void => {
  action.value = next;
  reason.value = '';
  approvalUsername.value = '';
  approvalPin.value = '';
  actionError.value = null;
};

const submitAction = async (): Promise<void> => {
  if (!selected.value || !action.value || !canSubmit.value) return;
  actionError.value = null;

  const payload = {
    reason: reason.value.trim(),
    approval_username: requiresPin.value ? approvalUsername.value.trim() : null,
    approval_pin: requiresPin.value ? approvalPin.value : null,
  };

  const job =
    action.value === 'reprint'
      ? await service.reprintJob(selected.value.id, payload)
      : await service.openDrawerForJob(selected.value.id, payload);

  if (!job) {
    actionError.value = 'Aksi cetak gagal diproses server. Periksa PIN/izin atau coba lagi.';
    return;
  }

  action.value = null;
  reason.value = '';
  approvalUsername.value = '';
  approvalPin.value = '';
};

const statusLabel = (status: string): string =>
  status === 'printed' ? 'Tercetak' : status === 'failed' ? 'Gagal' : 'Menunggu';
</script>

<template>
  <Teleport to="body">
    <div
      v-if="isOpen"
      data-testid="print-center-modal"
      class="fixed inset-0 z-[190] flex items-center justify-center bg-black/40 p-4 backdrop-blur-sm"
      @click.self="emit('close')"
    >
      <div class="flex max-h-[90vh] w-full max-w-4xl flex-col overflow-hidden rounded-3xl border border-custom-border bg-surface shadow-2xl">
        <header class="flex items-center justify-between border-b border-custom-border p-4">
          <div>
            <h2 class="text-base font-bold text-text-primary">Riwayat Cetak & Pratinjau</h2>
            <p class="text-xs text-text-secondary">Job cetak sesi ini. Cetak ulang atau buka laci dengan alasan.</p>
          </div>
          <button type="button" class="rounded-xl border border-custom-border px-3 py-1.5 text-xs font-semibold" @click="emit('close')">
            Tutup
          </button>
        </header>

        <div class="grid min-h-0 flex-1 gap-4 overflow-hidden p-4 md:grid-cols-[240px_minmax(0,1fr)]">
          <aside class="space-y-2 overflow-y-auto">
            <p v-if="store.recentJobs.length === 0" data-testid="print-center-empty" class="rounded-xl border border-dashed border-custom-border p-4 text-center text-xs text-text-secondary">
              Belum ada print job pada sesi ini.
            </p>
            <button
              v-for="job in store.recentJobs"
              :key="job.id"
              type="button"
              :data-testid="`print-center-job-${job.id}`"
              class="w-full rounded-xl border p-3 text-left text-xs transition-colors"
              :class="selected?.id === job.id ? 'border-primary bg-primary/5' : 'border-custom-border hover:bg-background'"
              @click="selectJob(job)"
            >
              <span class="flex items-center justify-between gap-2">
                <span class="font-bold">#{{ job.id }} · {{ job.document_type }}</span>
                <span
                  class="rounded-full px-2 py-0.5 text-[9px] font-bold"
                  :class="{
                    'bg-success/10 text-success': job.status === 'printed',
                    'bg-error/10 text-error': job.status === 'failed',
                    'bg-warning/10 text-warning': job.status === 'pending',
                  }"
                >
                  {{ statusLabel(job.status) }}
                </span>
              </span>
              <span class="mt-1 block text-[10px] text-text-secondary">
                {{ job.printer_name ?? 'Tanpa printer' }} · {{ job.reference_number ?? job.station_name ?? '—' }}
              </span>
            </button>
          </aside>

          <section class="flex min-h-0 flex-col gap-3 overflow-y-auto">
            <template v-if="selected">
              <div class="flex flex-wrap items-center justify-between gap-2 rounded-2xl border border-custom-border p-3 text-xs">
                <div>
                  <p class="font-bold text-text-primary">
                    {{ selected.document_type }} · {{ selected.printer_name ?? 'Tanpa printer' }}
                  </p>
                  <p class="text-text-secondary">
                    Copy #{{ selected.copy_number }} · {{ statusLabel(selected.status) }}
                  </p>
                </div>
                <div class="flex flex-wrap gap-2">
                  <button
                    type="button"
                    data-testid="print-action-reprint"
                    class="rounded-xl border border-primary/30 px-3 py-2 font-semibold text-primary"
                    @click="startAction('reprint')"
                  >
                    Cetak Ulang
                  </button>
                  <button
                    type="button"
                    data-testid="print-action-open-drawer"
                    class="rounded-xl border border-warning/40 px-3 py-2 font-semibold text-warning disabled:opacity-40"
                    :disabled="!selected.printer?.supports_cash_drawer"
                    @click="startAction('open-drawer')"
                  >
                    Buka Laci
                  </button>
                </div>
              </div>

              <form
                v-if="action"
                data-testid="print-action-form"
                class="space-y-3 rounded-2xl border border-primary/20 bg-primary/5 p-4 text-xs"
                @submit.prevent="submitAction"
              >
                <p class="font-bold text-text-primary">
                  {{ action === 'reprint' ? 'Cetak Ulang Job' : 'Buka Laci Kas' }}
                </p>
                <label class="block font-semibold">
                  Alasan (5–255 karakter)
                  <textarea
                    v-model="reason"
                    data-testid="print-action-reason"
                    rows="2"
                    maxlength="255"
                    class="mt-1 w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm"
                  ></textarea>
                </label>
                <p v-if="reason.length > 0 && !reasonValid" class="text-error">Alasan harus 5–255 karakter.</p>

                <div v-if="requiresPin" class="grid gap-2 sm:grid-cols-2">
                  <label class="block font-semibold">
                    Username Supervisor
                    <input
                      v-model="approvalUsername"
                      data-testid="print-action-username"
                      class="mt-1 w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm"
                    />
                  </label>
                  <label class="block font-semibold">
                    PIN Supervisor (6 digit)
                    <input
                      v-model="approvalPin"
                      data-testid="print-action-pin"
                      type="password"
                      inputmode="numeric"
                      maxlength="6"
                      class="mt-1 w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm"
                    />
                  </label>
                  <p v-if="requiresPin && approvalPin.length > 0 && !/^[0-9]{6}$/.test(approvalPin)" class="text-error sm:col-span-2">
                    PIN harus 6 digit angka.
                  </p>
                </div>

                <p v-if="actionError" role="alert" class="text-error">{{ actionError }}</p>

                <div class="flex gap-2">
                  <button
                    type="submit"
                    data-testid="print-action-submit"
                    class="rounded-xl bg-primary px-4 py-2 font-bold text-white disabled:opacity-40"
                    :disabled="!canSubmit"
                  >
                    Kirim
                  </button>
                  <button type="button" class="rounded-xl border border-custom-border px-3 py-2" @click="action = null">
                    Batal
                  </button>
                </div>
              </form>

              <PrintReceiptPreview
                :preview="selected.preview"
                :printer-name="selected.printer_name"
                :status="selected.status"
              />
            </template>
            <p v-else class="m-auto text-xs text-text-secondary">Pilih job untuk melihat pratinjau.</p>
          </section>
        </div>
      </div>
    </div>
  </Teleport>
</template>
