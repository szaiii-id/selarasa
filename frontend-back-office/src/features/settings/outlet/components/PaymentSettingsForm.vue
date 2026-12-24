<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useShiftStore } from '@/features/shifts/stores/shiftStore';
import { isOutletInactiveMessage } from '../utils/outletInactive';

const props = defineProps<{
  canEdit: boolean;
  outletInactive: boolean;
}>();

const shiftStore = useShiftStore();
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

watch(
  () => shiftStore.paymentSetting,
  (setting) => {
    if (setting) syncForm();
  },
);

onMounted(async () => {
  shiftStore.paymentSetting = null;
  shiftStore.errorMessage = null;
  shiftStore.validationErrors = {};
  saved.value = false;

  await shiftStore.fetchPaymentSettings();
  syncForm();
});

const toggleMethod = (method: string, checked: boolean): void => {
  if (method === 'cash') return;
  form.value.enabled_payment_methods = checked
    ? [...new Set([...form.value.enabled_payment_methods, method])]
    : form.value.enabled_payment_methods.filter((item) => item !== method);
};

const save = async (): Promise<void> => {
  if (!editable.value || shiftStore.isLoading) return;

  saved.value = false;
  const ok = await shiftStore.updatePaymentSettings({
    ...form.value,
    expected_version: shiftStore.paymentSetting?.version ?? 0,
  });

  if (ok) {
    syncForm();
    saved.value = true;
  }
};
</script>

<template>
  <section
    class="rounded-3xl border border-white/60 bg-surface/60 p-5 md:p-6 space-y-5"
    aria-labelledby="payment-settings-title"
    data-testid="payment-settings-form"
  >
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h2 id="payment-settings-title" class="text-sm font-bold">Pengaturan Pembayaran</h2>
        <p class="mt-0.5 text-[11px] text-text-secondary">
          Pembulatan tunai, metode aktif, kewajiban referensi, dan batas split.
        </p>
      </div>
      <span class="font-mono text-[10px] text-text-secondary">
        v{{ shiftStore.paymentSetting?.version ?? 0 }}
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
      v-if="shiftStore.isLoading && !shiftStore.paymentSetting"
      class="flex items-center gap-3 text-xs text-text-secondary"
      role="status"
    >
      <span class="h-4 w-4 animate-spin rounded-full border-2 border-primary border-t-transparent" aria-hidden="true"></span>
      Memuat pengaturan pembayaran…
    </div>

    <form v-if="shiftStore.paymentSetting" class="space-y-4" @submit.prevent="save">
      <div class="grid gap-4 md:grid-cols-2">
        <label class="text-[11px]">
          <span class="font-semibold">Mode pembulatan tunai</span>
          <select
            id="payment-rounding-mode"
            v-model="form.cash_rounding_mode"
            :disabled="!editable"
            class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2 disabled:opacity-60"
          >
            <option v-for="mode in roundingModes" :key="mode.value" :value="mode.value">
              {{ mode.label }}
            </option>
          </select>
          <span v-if="shiftStore.validationErrors.cash_rounding_mode" class="mt-1 block text-error">
            {{ shiftStore.validationErrors.cash_rounding_mode[0] }}
          </span>
        </label>

        <label class="text-[11px]">
          <span class="font-semibold">Maks. baris split (1–10)</span>
          <input
            id="payment-max-split"
            v-model.number="form.max_split_payments"
            type="number"
            min="1"
            max="10"
            :disabled="!editable"
            class="mt-1 w-full rounded-lg border border-custom-border bg-surface px-3 py-2 disabled:opacity-60"
          />
          <span v-if="shiftStore.validationErrors.max_split_payments" class="mt-1 block text-error">
            {{ shiftStore.validationErrors.max_split_payments[0] }}
          </span>
        </label>

        <fieldset class="text-[11px] md:col-span-2">
          <legend class="font-semibold">Metode aktif (cash selalu aktif)</legend>
          <label
            v-for="method in methods"
            :key="method"
            class="mt-1 mr-3 inline-flex items-center gap-1"
          >
            <input
              :id="`payment-method-${method}`"
              type="checkbox"
              :checked="form.enabled_payment_methods.includes(method)"
              :disabled="!editable || method === 'cash'"
              @change="toggleMethod(method, ($event.target as HTMLInputElement).checked)"
            />
            {{ method }}
          </label>
        </fieldset>

        <label class="flex items-center gap-2 text-[11px]">
          <input
            id="payment-require-reference-edc"
            v-model="form.require_reference_for_edc"
            type="checkbox"
            :disabled="!editable"
          />
          <span class="font-semibold">Wajib referensi EDC</span>
        </label>

        <label class="flex items-center gap-2 text-[11px]">
          <input
            id="payment-require-reference-transfer"
            v-model="form.require_reference_for_transfer"
            type="checkbox"
            :disabled="!editable"
          />
          <span class="font-semibold">Wajib referensi transfer</span>
        </label>
      </div>

      <p v-if="outletInactive" class="rounded-xl border border-warning/30 bg-warning/10 p-3 text-xs text-warning">
        Outlet nonaktif. Pengaturan pembayaran hanya dapat dibaca.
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
