<script setup lang="ts">
import { ref } from 'vue';
import { useShiftStore } from '@/features/shifts/stores/shiftStore';
import { useAuthStore } from '@/shared/stores/authStore';
import { formatRupiah, toMinorUnits } from '@shared/utils/money';

const shiftStore = useShiftStore();
const authStore = useAuthStore();

const isOpen = ref(false);
const saved = ref(false);

const form = ref({
  cash_out_approval_threshold: '',
  variance_note_threshold: '',
  blind_close_enabled: true,
  enforce_cash_out_balance_guard: true,
});

const canEdit = (): boolean => authStore.user?.role === 'admin';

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

const toggle = async (): Promise<void> => {
  isOpen.value = !isOpen.value;

  if (!isOpen.value) return;

  saved.value = false;

  if (await shiftStore.fetchReconciliationSettings()) {
    syncForm();
  }
};

const save = async (): Promise<void> => {
  saved.value = await shiftStore.updateReconciliationSettings({
    ...form.value,
    expected_version: shiftStore.reconciliationSetting?.version ?? 0,
  });

  if (saved.value) {
    syncForm();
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
  <div class="border-t border-custom-border p-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <div>
        <p class="text-xs font-bold uppercase tracking-wider">Pengaturan Rekonsiliasi Kas</p>
        <p class="mt-0.5 text-[11px] text-text-secondary">
          Ambang otorisasi supervisor, selisih, blind close, dan guard saldo laci.
        </p>
      </div>
      <button type="button" class="rounded-xl border border-custom-border px-3 py-1.5 text-[11px] font-semibold hover:bg-white/60" @click="toggle">
        {{ isOpen ? 'Tutup' : 'Lihat Pengaturan' }}
      </button>
    </div>

    <div v-if="isOpen" class="mt-4 space-y-3">
      <p v-if="shiftStore.errorMessage" class="rounded-xl border border-error/30 bg-error/5 p-2 text-[11px] font-semibold text-error">
        {{ shiftStore.errorMessage }}
      </p>

      <div v-if="shiftStore.reconciliationSetting" class="grid gap-3 md:grid-cols-2">
        <label class="text-[11px]">
          <span class="font-semibold">Ambang CASH_OUT (Rp)</span>
          <input v-model="form.cash_out_approval_threshold" class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2 tabular-nums" :disabled="!canEdit()" />
          <span class="text-text-secondary">Saat ini: {{ display(shiftStore.reconciliationSetting.cash_out_approval_threshold) }}</span>
        </label>
        <label class="text-[11px]">
          <span class="font-semibold">Ambang catatan selisih (Rp)</span>
          <input v-model="form.variance_note_threshold" class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2 tabular-nums" :disabled="!canEdit()" />
          <span class="text-text-secondary">Saat ini: {{ display(shiftStore.reconciliationSetting.variance_note_threshold) }}</span>
        </label>
        <label class="flex items-center gap-2 text-[11px]">
          <input v-model="form.blind_close_enabled" type="checkbox" :disabled="!canEdit()" />
          <span class="font-semibold">Blind close (sembunyikan ekspektasi kasir)</span>
        </label>
        <label class="flex items-center gap-2 text-[11px]">
          <input v-model="form.enforce_cash_out_balance_guard" type="checkbox" :disabled="!canEdit()" />
          <span class="font-semibold">Guard saldo laci untuk CASH_OUT</span>
        </label>
      </div>

      <div class="flex items-center gap-3">
        <button
          type="button"
          class="rounded-xl bg-primary px-4 py-2 text-[11px] font-bold text-surface disabled:opacity-40"
          :disabled="!canEdit() || shiftStore.isLoading"
          @click="save"
        >
          Simpan Pengaturan
        </button>
        <span v-if="!canEdit()" class="text-[11px] text-text-secondary">Hanya admin dapat mengubah.</span>
        <span v-if="saved" class="text-[11px] font-semibold text-success">Tersimpan.</span>
      </div>
    </div>
  </div>
</template>
