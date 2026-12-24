<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useDiningStore } from '@/features/dining/stores/diningStore';
import { isOutletInactiveMessage } from '../utils/outletInactive';

const props = defineProps<{
  canEdit: boolean;
  outletInactive: boolean;
}>();

const diningStore = useDiningStore();
const saved = ref(false);

const form = ref({
  enforce_stock_soft_check: true,
  require_pin_for_reprint: false,
  allow_hold_without_table: true,
});

const outletInactive = computed(
  () => props.outletInactive || isOutletInactiveMessage(diningStore.errorMessage),
);
const editable = computed(() => props.canEdit && !outletInactive.value);
const errorText = computed(() => {
  if (isOutletInactiveMessage(diningStore.errorMessage)) {
    return 'Outlet nonaktif. Pengaturan hanya dapat dibaca.';
  }
  return diningStore.errorMessage;
});

const syncForm = (): void => {
  const setting = diningStore.setting;
  if (!setting) return;

  form.value = {
    enforce_stock_soft_check: setting.enforce_stock_soft_check,
    require_pin_for_reprint: setting.require_pin_for_reprint,
    allow_hold_without_table: setting.allow_hold_without_table,
  };
};

watch(
  () => diningStore.setting,
  (setting) => {
    if (setting) syncForm();
  },
);

onMounted(async () => {
  diningStore.setting = null;
  diningStore.errorMessage = null;
  saved.value = false;

  await diningStore.loadSettings();
  syncForm();
});

const save = async (): Promise<void> => {
  if (!editable.value || diningStore.isLoading) return;

  saved.value = false;
  const ok = await diningStore.updateSettings({ ...form.value });

  if (ok) {
    syncForm();
    saved.value = true;
  }
};
</script>

<template>
  <section
    class="rounded-3xl border border-white/60 bg-surface/60 p-5 md:p-6 space-y-5"
    aria-labelledby="dining-settings-title"
    data-testid="dining-settings-form"
  >
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h2 id="dining-settings-title" class="text-sm font-bold">Pengaturan Open Bill</h2>
        <p class="mt-0.5 text-[11px] text-text-secondary">
          Kebijakan stock soft-check, reprint bill, dan hold order tanpa meja.
        </p>
      </div>
      <span class="font-mono text-[10px] text-text-secondary">
        v{{ diningStore.setting?.version ?? 0 }}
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
      v-if="diningStore.isLoading && !diningStore.setting"
      class="flex items-center gap-3 text-xs text-text-secondary"
      role="status"
    >
      <span class="h-4 w-4 animate-spin rounded-full border-2 border-primary border-t-transparent" aria-hidden="true"></span>
      Memuat pengaturan Open Bill…
    </div>

    <form v-if="diningStore.setting" class="space-y-4" @submit.prevent="save">
      <div class="space-y-3">
        <label class="flex items-center gap-2 text-xs">
          <input
            id="dining-enforce-stock-soft-check"
            v-model="form.enforce_stock_soft_check"
            type="checkbox"
            :disabled="!editable"
          />
          <span class="font-semibold">Soft-check stok saat fire</span>
        </label>

        <label class="flex items-center gap-2 text-xs">
          <input
            id="dining-require-pin-reprint"
            v-model="form.require_pin_for_reprint"
            type="checkbox"
            :disabled="!editable"
          />
          <span class="font-semibold">Wajib PIN supervisor saat reprint bill</span>
        </label>

        <label class="flex items-center gap-2 text-xs">
          <input
            id="dining-allow-hold-without-table"
            v-model="form.allow_hold_without_table"
            type="checkbox"
            :disabled="!editable"
          />
          <span class="font-semibold">Izinkan Hold Order tanpa meja</span>
        </label>
      </div>

      <p v-if="outletInactive" class="rounded-xl border border-warning/30 bg-warning/10 p-3 text-xs text-warning">
        Outlet nonaktif. Pengaturan Open Bill hanya dapat dibaca.
      </p>

      <div class="flex flex-wrap items-center gap-3">
        <button
          v-if="editable"
          type="submit"
          :disabled="diningStore.isLoading"
          class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-40"
        >
          Simpan Pengaturan
        </button>
        <span v-if="!canEdit" class="text-[11px] text-text-secondary">Hanya admin dapat mengubah.</span>
        <span class="text-[11px] text-text-secondary">
          Versi: {{ diningStore.setting.version }}
        </span>
        <span v-if="saved" role="status" class="text-[11px] font-semibold text-success">Tersimpan.</span>
      </div>
    </form>
  </section>
</template>
