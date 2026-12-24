<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useShiftStore } from '@/features/shifts/stores/shiftStore';
import { formatRupiah, toMinorUnits } from '@shared/utils/money';
import { isOutletInactiveMessage } from '../utils/outletInactive';

const props = defineProps<{
  canEdit: boolean;
  outletInactive: boolean;
}>();

const shiftStore = useShiftStore();
const saved = ref(false);

const form = ref({
  cash_out_approval_threshold: '',
  variance_note_threshold: '',
  blind_close_enabled: true,
  enforce_cash_out_balance_guard: true,
});

const outletInactive = computed(
  () => props.outletInactive || isOutletInactiveMessage(shiftStore.errorMessage),
);
const editable = computed(() => props.canEdit && !outletInactive.value);
const errorText = computed(() => {
  if (isOutletInactiveMessage(shiftStore.errorMessage)) {
    return 'Outlet nonaktif. Pengaturan hanya dapat dibaca.';
  }
  return shiftStore.errorMessage;
});

const syncForm = (): void => {
  const setting = shiftStore.reconciliationSetting;
  if (!setting) return;

  form.value = {
    cash_out_approval_threshold: setting.cash_out_approval_threshold,
    variance_note_threshold: setting.variance_note_threshold,
    blind_close_enabled: setting.blind_close_enabled,
    enforce_cash_out_balance_guard: setting.enforce_cash_out_balance_guard,
  };
};

watch(
  () => shiftStore.reconciliationSetting,
  (setting) => {
    if (setting) syncForm();
  },
);

onMounted(async () => {
  shiftStore.reconciliationSetting = null;
  shiftStore.errorMessage = null;
  shiftStore.validationErrors = {};
  saved.value = false;

  await shiftStore.fetchReconciliationSettings();
  syncForm();
});

const save = async (): Promise<void> => {
  if (!editable.value || shiftStore.isLoading) return;

  saved.value = false;
  const ok = await shiftStore.updateReconciliationSettings({
    ...form.value,
    expected_version: shiftStore.reconciliationSetting?.version ?? 0,
  });

  if (ok) {
    syncForm();
    saved.value = true;
  }
};

const display = (value: string): string => {
  try {
    return formatRupiah(toMinorUnits(value));
  } catch {
    return value;
  }
};
</script>

<template>
  <section
    class="rounded-3xl border border-white/60 bg-surface/60 p-5 md:p-6 space-y-5"
    aria-labelledby="reconciliation-settings-title"
    data-testid="reconciliation-settings-form"
  >
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h2 id="reconciliation-settings-title" class="text-sm font-bold">Pengaturan Rekonsiliasi Kas</h2>
        <p class="mt-0.5 text-[11px] text-text-secondary">
          Ambang otorisasi supervisor, selisih, blind close, dan guard saldo laci.
        </p>
      </div>
      <span class="font-mono text-[10px] text-text-secondary">
        v{{ shiftStore.reconciliationSetting?.version ?? 0 }}
      </span>
    </div>

    <p
      v-if="errorText"
      role="alert"
      class="rounded-xl border border-error/30 bg-error/5 p-3 text-xs font-semibold text-error"
    >
      {{ errorText }}
    </p>

    <div
      v-if="shiftStore.isLoading && !shiftStore.reconciliationSetting"
      class="flex items-center gap-3 text-xs text-text-secondary"
      role="status"
    >
      <span class="h-4 w-4 animate-spin rounded-full border-2 border-primary border-t-transparent" aria-hidden="true"></span>
      Memuat pengaturan rekonsiliasi…
    </div>

    <form v-if="shiftStore.reconciliationSetting" class="space-y-4" @submit.prevent="save">
      <div class="grid gap-4 md:grid-cols-2">
        <label class="text-[11px]">
          <span class="font-semibold">Ambang CASH_OUT (Rp)</span>
          <input
            id="reconciliation-cash-out-threshold"
            v-model="form.cash_out_approval_threshold"
            type="text"
            inputmode="decimal"
            :disabled="!editable"
            class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2 tabular-nums disabled:opacity-60"
          />
          <span class="text-text-secondary">
            Saat ini: {{ display(shiftStore.reconciliationSetting.cash_out_approval_threshold) }}
          </span>
          <span v-if="shiftStore.validationErrors.cash_out_approval_threshold" class="mt-1 block text-error">
            {{ shiftStore.validationErrors.cash_out_approval_threshold[0] }}
          </span>
        </label>

        <label class="text-[11px]">
          <span class="font-semibold">Ambang catatan selisih (Rp)</span>
          <input
            id="reconciliation-variance-note-threshold"
            v-model="form.variance_note_threshold"
            type="text"
            inputmode="decimal"
            :disabled="!editable"
            class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2 tabular-nums disabled:opacity-60"
          />
          <span class="text-text-secondary">
            Saat ini: {{ display(shiftStore.reconciliationSetting.variance_note_threshold) }}
          </span>
          <span v-if="shiftStore.validationErrors.variance_note_threshold" class="mt-1 block text-error">
            {{ shiftStore.validationErrors.variance_note_threshold[0] }}
          </span>
        </label>

        <label class="flex items-center gap-2 text-[11px]">
          <input
            id="reconciliation-blind-close"
            v-model="form.blind_close_enabled"
            type="checkbox"
            :disabled="!editable"
          />
          <span class="font-semibold">Blind close (sembunyikan ekspektasi kasir)</span>
        </label>

        <label class="flex items-center gap-2 text-[11px]">
          <input
            id="reconciliation-balance-guard"
            v-model="form.enforce_cash_out_balance_guard"
            type="checkbox"
            :disabled="!editable"
          />
          <span class="font-semibold">Guard saldo laci untuk CASH_OUT</span>
        </label>
      </div>

      <p v-if="outletInactive" class="rounded-xl border border-warning/30 bg-warning/10 p-3 text-xs text-warning">
        Outlet nonaktif. Pengaturan rekonsiliasi hanya dapat dibaca.
      </p>

      <div class="flex flex-wrap items-center gap-3">
        <button
          v-if="editable"
          type="submit"
          :disabled="shiftStore.isLoading"
          class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-40"
        >
          Simpan Pengaturan
        </button>
        <span v-if="!canEdit" class="text-[11px] text-text-secondary">Hanya admin dapat mengubah.</span>
        <span v-if="saved" role="status" class="text-[11px] font-semibold text-success">Tersimpan.</span>
      </div>
    </form>
  </section>
</template>
