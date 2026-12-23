<script setup lang="ts">
import { ref } from 'vue';
import { useShiftStore } from '@/features/shifts/stores/shiftStore';
import { useAuthStore } from '@/shared/stores/authStore';

const shiftStore = useShiftStore();
const authStore = useAuthStore();

const isOpen = ref(false);
const saved = ref(false);

const methods = ['cash', 'qris', 'edc_debit', 'edc_credit', 'bank_transfer'] as const;
const roundingModes = [
  { value: 'none', label: 'Tidak Ada' },
  { value: 'nearest_100', label: 'Terdekat Rp100' },
  { value: 'nearest_500', label: 'Terdekat Rp500' },
  { value: 'down_100', label: 'Ke Bawah Rp100' },
  { value: 'down_500', label: 'Ke Bawah Rp500' },
];

const form = ref({
  cash_rounding_mode: 'none',
  enabled_payment_methods: [...methods] as string[],
  require_reference_for_edc: false,
  require_reference_for_transfer: false,
  max_split_payments: 4,
});

const canEdit = (): boolean => authStore.user?.role === 'admin';

const syncForm = (): void => {
  const setting = shiftStore.paymentSetting;
  if (!setting) return;

  form.value = {
    cash_rounding_mode: setting.cash_rounding_mode,
    enabled_payment_methods: [...setting.enabled_payment_methods],
    require_reference_for_edc: setting.require_reference_for_edc,
    require_reference_for_transfer: setting.require_reference_for_transfer,
    max_split_payments: setting.max_split_payments,
  };
};

const toggle = async (): Promise<void> => {
  isOpen.value = !isOpen.value;

  if (!isOpen.value) return;

  saved.value = false;

  if (await shiftStore.fetchPaymentSettings()) {
    syncForm();
  }
};

const save = async (): Promise<void> => {
  saved.value = await shiftStore.updatePaymentSettings({
    ...form.value,
    expected_version: shiftStore.paymentSetting?.version ?? 0,
  });

  if (saved.value) {
    syncForm();
  }
};
</script>

<template>
  <div class="border-t border-custom-border p-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <div>
        <p class="text-xs font-bold uppercase tracking-wider">Pengaturan Pembayaran</p>
        <p class="mt-0.5 text-[11px] text-text-secondary">
          Pembulatan tunai, metode aktif, kewajiban referensi, dan batas split.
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

      <div v-if="shiftStore.paymentSetting" class="grid gap-3 md:grid-cols-2">
        <label class="text-[11px]">
          <span class="font-semibold">Mode pembulatan tunai</span>
          <select v-model="form.cash_rounding_mode" class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2" :disabled="!canEdit()">
            <option v-for="mode in roundingModes" :key="mode.value" :value="mode.value">{{ mode.label }}</option>
          </select>
        </label>

        <label class="text-[11px]">
          <span class="font-semibold">Maks. baris split (1–10)</span>
          <input v-model.number="form.max_split_payments" type="number" min="1" max="10" class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2" :disabled="!canEdit()" />
        </label>

        <fieldset class="text-[11px] md:col-span-2">
          <legend class="font-semibold">Metode aktif (cash selalu aktif)</legend>
          <label v-for="method in methods" :key="method" class="mt-1 mr-3 inline-flex items-center gap-1">
            <input
              type="checkbox"
              :checked="form.enabled_payment_methods.includes(method)"
              :disabled="!canEdit() || method === 'cash'"
              @change="form.enabled_payment_methods = $event.target && ($event.target as HTMLInputElement).checked
                ? [...new Set([...form.enabled_payment_methods, method])]
                : form.enabled_payment_methods.filter((item) => item !== method)"
            />
            {{ method }}
          </label>
        </fieldset>

        <label class="flex items-center gap-2 text-[11px]">
          <input v-model="form.require_reference_for_edc" type="checkbox" :disabled="!canEdit()" />
          <span class="font-semibold">Wajib referensi EDC</span>
        </label>
        <label class="flex items-center gap-2 text-[11px]">
          <input v-model="form.require_reference_for_transfer" type="checkbox" :disabled="!canEdit()" />
          <span class="font-semibold">Wajib referensi transfer</span>
        </label>
      </div>

      <div class="flex items-center gap-3">
        <button type="button" class="rounded-xl bg-primary px-4 py-2 text-[11px] font-bold text-surface disabled:opacity-40" :disabled="!canEdit() || shiftStore.isLoading" @click="save">
          Simpan Pengaturan
        </button>
        <span v-if="!canEdit()" class="text-[11px] text-text-secondary">Hanya admin dapat mengubah.</span>
        <span v-if="saved" class="text-[11px] font-semibold text-success">Tersimpan.</span>
      </div>
    </div>
  </div>
</template>
