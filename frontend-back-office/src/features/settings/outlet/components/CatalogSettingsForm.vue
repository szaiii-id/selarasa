<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useCatalogSettingStore } from '@/features/catalog/recipes/stores/catalogSettingStore';
import { formatPercentInput, normalizePercentInput } from '@/features/catalog/recipes/utils/percent';
import { useDateFormat } from '@/shared/composables/useDateFormat';
import { isOutletInactiveMessage } from '../utils/outletInactive';

const props = defineProps<{
  canEdit: boolean;
  outletInactive: boolean;
}>();

const store = useCatalogSettingStore();
const { formatDateTime } = useDateFormat();

const form = ref('');
/** Last value written into the input, to tell typing from a late API response. */
const seeded = ref('');
const saved = ref(false);

const outletInactive = computed(
  () => props.outletInactive || isOutletInactiveMessage(store.errorMessage),
);
const editable = computed(() => props.canEdit && !outletInactive.value);

const normalized = computed(() => normalizePercentInput(form.value));
const isInvalid = computed(() => form.value.trim() !== '' && normalized.value === null);
const fieldError = computed(() => store.validationErrors.target_food_cost_percent?.[0] ?? null);

const errorText = computed(() => {
  if (isOutletInactiveMessage(store.errorMessage)) {
    return 'Outlet nonaktif. Pengaturan hanya dapat dibaca.';
  }
  return store.errorMessage;
});

const settingMeta = computed(() => {
  if (!store.setting?.updated_at) return null;
  const author = store.setting.updated_by ? ` oleh ${store.setting.updated_by}` : '';
  return `Terakhir diubah ${formatDateTime(store.setting.updated_at)}${author}.`;
});

const seedForm = (): void => {
  form.value = formatPercentInput(store.setting?.target_food_cost_percent);
  seeded.value = form.value;
};

watch(
  () => store.setting,
  (setting) => {
    if (!setting) return;
    if (form.value !== seeded.value) return;
    seedForm();
  },
);

onMounted(async () => {
  store.setting = null;
  store.clearErrors();
  form.value = '';
  seeded.value = '';
  saved.value = false;

  await store.fetchSetting();
  if (store.setting && form.value === seeded.value) {
    seedForm();
  }
});

const handleSubmit = async (): Promise<void> => {
  if (!editable.value || store.isSaving || normalized.value === null) return;

  saved.value = false;

  const ok = await store.saveSetting({ target_food_cost_percent: normalized.value });
  if (!ok) return;

  seedForm();
  saved.value = true;
};
</script>

<template>
  <section
    class="rounded-3xl border border-white/60 bg-surface/60 p-5 md:p-6 space-y-5"
    aria-labelledby="catalog-settings-title"
    data-testid="catalog-settings-form"
  >
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h2 id="catalog-settings-title" class="text-sm font-bold">Target food cost</h2>
        <p class="mt-0.5 text-[11px] text-text-secondary">
          Batas food cost yang dipakai untuk menandai margin varian.
        </p>
      </div>
      <span class="font-mono text-[10px] text-text-secondary">
        Outlet #{{ store.setting?.outlet_id ?? '—' }}
      </span>
    </div>

    <p
      v-if="errorText"
      role="alert"
      class="rounded-xl border border-error/20 bg-error/10 p-3 text-xs text-error flex gap-2"
    >
      <svg class="mt-0.5 h-4 w-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
      </svg>
      <span>{{ errorText }}</span>
    </p>

    <div
      v-if="store.isLoading && !store.setting"
      class="flex items-center gap-3 text-xs text-text-secondary"
      role="status"
    >
      <span class="h-4 w-4 animate-spin rounded-full border-2 border-primary border-t-transparent" aria-hidden="true"></span>
      Memuat target food cost…
    </div>

    <form class="space-y-4" @submit.prevent="handleSubmit">
      <div>
        <label for="food-cost-target" class="mb-2 block text-[10px] font-bold uppercase tracking-widest text-text-secondary">
          Target food cost (%)
          <span v-if="editable" class="text-error" aria-hidden="true">*</span>
        </label>
        <input
          id="food-cost-target"
          v-model="form"
          type="text"
          inputmode="decimal"
          name="target_food_cost_percent"
          autocomplete="off"
          placeholder="Contoh: 35"
          :disabled="!editable || (store.isLoading && !store.setting)"
          :aria-invalid="(isInvalid && form.trim() !== '') || !!fieldError"
          :aria-describedby="
            fieldError || (isInvalid && form.trim() !== '')
              ? 'food-cost-target-error'
              : 'food-cost-target-hint'
          "
          class="w-full max-w-md rounded-xl border bg-white/60 px-4 py-2.5 text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30 disabled:cursor-not-allowed disabled:opacity-60"
          :class="
            fieldError || (isInvalid && form.trim() !== '')
              ? 'border-error'
              : 'border-white/70'
          "
        />

        <p
          v-if="fieldError || (isInvalid && form.trim() !== '')"
          id="food-cost-target-error"
          class="mt-1.5 text-[11px] font-medium text-error"
        >
          {{ fieldError ?? 'Masukkan angka antara 0,01 dan 100 dengan maksimal dua desimal.' }}
        </p>
        <p v-else id="food-cost-target-hint" class="mt-1.5 text-[10px] text-text-secondary">
          Antara 0,01 dan 100. Ditampilkan format id-ID, dikirim sebagai desimal titik
          {{ normalized ? `(${normalized})` : '(contoh: 35.00)' }}.
        </p>
      </div>

      <div
        v-if="outletInactive"
        class="max-w-md rounded-xl border border-warning/30 bg-warning/10 p-3 text-xs text-warning"
      >
        Outlet nonaktif. Pengaturan target food cost hanya dapat dibaca.
      </div>
      <div
        v-else-if="!canEdit"
        class="max-w-md rounded-xl border border-info/20 bg-info/5 p-3 text-xs text-info flex gap-2"
      >
        <svg class="mt-0.5 h-4 w-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
        </svg>
        <span>Hanya admin yang dapat mengubah target food cost.</span>
      </div>

      <p v-if="settingMeta" class="text-[10px] text-text-secondary">{{ settingMeta }}</p>

      <div class="flex flex-wrap items-center gap-3">
        <button
          v-if="editable"
          type="submit"
          :disabled="store.isSaving || normalized === null"
          class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-40"
        >
          {{ store.isSaving ? 'Menyimpan…' : 'Simpan target' }}
        </button>
        <span v-if="saved" role="status" class="text-[11px] font-semibold text-success">
          Tersimpan.
        </span>
      </div>
    </form>
  </section>
</template>
