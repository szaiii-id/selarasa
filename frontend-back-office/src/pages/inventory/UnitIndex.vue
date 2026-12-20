<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { storeToRefs } from 'pinia';
import { useRoute, useRouter } from 'vue-router';
import { useUnitStore } from '@/features/inventory/units/stores/unitStore';
import { useMaterialOptions } from '@/features/inventory/materials/composables/useMaterialOptions';
import { useModal } from '@/shared/composables/useModal';
import type {
  Unit,
  UnitConversion,
  UnitConversionPayload,
  UnitDimension,
  UnitPayload,
  UnitTabKey,
} from '@/features/inventory/units/types/unit';
import { UNIT_DIMENSION_OPTIONS } from '@/features/inventory/units/types/unit';

import UnitTabs from '@/features/inventory/units/components/UnitTabs.vue';
import UnitTable from '@/features/inventory/units/components/UnitTable.vue';
import UnitFormModal from '@/features/inventory/units/components/UnitFormModal.vue';
import ConversionTable from '@/features/inventory/units/components/ConversionTable.vue';
import ConversionFormModal from '@/features/inventory/units/components/ConversionFormModal.vue';
import AffectedVariantsAlert from '@/shared/components/common/AffectedVariantsAlert.vue';
import ConfirmModal from '@shared/components/ConfirmModal.vue';
import SuccessModal from '@/shared/components/common/SuccessModal.vue';

// ==========================================
// STORES
// ==========================================
const unitStore = useUnitStore();
const {
  units,
  globalConversions,
  ingredientConversions,
  materialUnits,
  isLoading,
  errorMessage,
  validationErrors,
  affectedVariants,
} = storeToRefs(unitStore);

const materialOptionsState = useMaterialOptions();
const materialOptions = materialOptionsState.options;

// ==========================================
// ROUTING / TAB STATE (tersimpan di URL)
// ==========================================
const route = useRoute();
const router = useRouter();

const TAB_KEYS: UnitTabKey[] = ['units', 'global', 'ingredient'];

const initialTab = (): UnitTabKey => {
  const queryTab = route.query.tab;
  return typeof queryTab === 'string' && TAB_KEYS.includes(queryTab as UnitTabKey)
    ? (queryTab as UnitTabKey)
    : 'units';
};

const activeTab = ref<UnitTabKey>(initialTab());
const selectedMaterialId = ref<number | ''>(
  typeof route.query.material === 'string' && route.query.material !== ''
    ? Number(route.query.material)
    : ''
);

const syncQuery = () => {
  const query: Record<string, string> = {};
  if (activeTab.value !== 'units') query.tab = activeTab.value;
  if (selectedMaterialId.value !== '') query.material = String(selectedMaterialId.value);

  router.replace({ query }).catch(() => {
    // Abaikan kegagalan navigasi saat guard berjalan.
  });
};

// ==========================================
// DERIVED DATA
// ==========================================
const selectedMaterial = computed(
  () => materialOptions.value.find((option) => option.value === selectedMaterialId.value) ?? null
);

const materialBaseUnit = computed(
  () => materialUnits.value.find((unit) => unit.is_base_unit) ?? null
);

/** Rantai konversi per bahan memperhitungkan aturan global + aturan bahan. */
const ingredientPool = computed<UnitConversion[]>(() => [
  ...globalConversions.value,
  ...ingredientConversions.value,
]);

const unitSearch = ref('');
const unitDimension = ref<UnitDimension | ''>('');

const filteredUnits = computed(() => {
  const term = unitSearch.value.trim().toLowerCase();

  return units.value.filter((unit) => {
    const matchesTerm =
      term === '' ||
      unit.code.toLowerCase().includes(term) ||
      unit.name.toLowerCase().includes(term);
    const matchesDimension =
      unitDimension.value === '' || unit.dimension === unitDimension.value;

    return matchesTerm && matchesDimension;
  });
});

const addLabel = computed(() =>
  activeTab.value === 'units' ? 'Tambah Satuan' : 'Tambah Konversi'
);

const addDisabled = computed(
  () => activeTab.value === 'ingredient' && selectedMaterialId.value === ''
);

// ==========================================
// DATA LOADING
// ==========================================
const loadUnits = () => unitStore.fetchUnits({ all: 'true' });
const loadGlobalConversions = () => unitStore.fetchGlobalConversions();
const loadIngredientConversions = () => {
  if (selectedMaterialId.value === '') return Promise.resolve();
  return unitStore.fetchIngredientConversions(Number(selectedMaterialId.value));
};
const loadMaterialContext = () => {
  if (selectedMaterialId.value === '') {
    unitStore.clearMaterialContext();
    return Promise.resolve();
  }
  return unitStore.fetchMaterialContext(Number(selectedMaterialId.value));
};

const loadIngredientTab = () =>
  Promise.all([loadIngredientConversions(), loadMaterialContext()]);

const reloadAll = () =>
  Promise.all([loadUnits(), loadGlobalConversions(), loadIngredientTab()]);

onMounted(async () => {
  await Promise.all([loadUnits(), loadGlobalConversions(), materialOptionsState.load()]);
  if (activeTab.value === 'ingredient' && selectedMaterialId.value !== '') {
    await loadIngredientTab();
  }
});

watch(selectedMaterialId, async () => {
  syncQuery();
  await loadIngredientTab();
});

watch(activeTab, async (tab) => {
  syncQuery();
  if (tab === 'ingredient' && selectedMaterialId.value !== '') {
    await loadIngredientTab();
  }
});

// ==========================================
// MODALS
// ==========================================
const unitFormModal = useModal<Unit | null>(null);
const conversionFormModal = useModal<UnitConversion | null>(null);
const successModal = useModal({ title: '', message: '' });

interface DeleteTarget {
  kind: 'unit' | 'conversion';
  id: number;
  label: string;
}

const confirmModal = useModal<DeleteTarget | null>(null);

const confirmTitle = computed(() =>
  confirmModal.data.value?.kind === 'unit' ? 'Hapus Satuan?' : 'Hapus Konversi?'
);

const confirmMessage = computed(() => {
  const target = confirmModal.data.value;
  if (!target) return '';

  return target.kind === 'unit'
    ? `Satuan "${target.label}" akan dihapus permanen. Satuan yang masih dipakai bahan, konversi, atau riwayat stok tidak dapat dihapus.`
    : `Konversi "${target.label}" akan dihapus permanen.`;
});

// ==========================================
// ACTIONS
// ==========================================
const handleAdd = () => {
  unitStore.clearErrors();

  if (activeTab.value === 'units') {
    unitFormModal.open(null);
    return;
  }

  if (activeTab.value === 'ingredient' && selectedMaterialId.value === '') return;

  conversionFormModal.open(null);
};

const handleEditUnit = (unit: Unit) => {
  unitStore.clearErrors();
  unitFormModal.open(unit);
};

const handleEditConversion = (conversion: UnitConversion) => {
  unitStore.clearErrors();
  conversionFormModal.open(conversion);
};

const handleUnitSubmit = async (payload: UnitPayload) => {
  const editing = unitFormModal.data.value;
  const success = editing
    ? await unitStore.updateUnit(editing.id, payload)
    : !!(await unitStore.createUnit(payload));

  if (!success) return;

  unitFormModal.close();
  successModal.open({
    title: editing ? 'Satuan Diperbarui' : 'Satuan Dibuat',
    message: `Satuan "${payload.code}" berhasil ${editing ? 'diperbarui' : 'ditambahkan'}.`,
  });
  await reloadAll();
};

const handleConversionSubmit = async (payload: UnitConversionPayload) => {
  const editing = conversionFormModal.data.value;
  const success = editing
    ? await unitStore.updateConversion(editing.id, payload)
    : !!(await unitStore.createConversion(payload));

  if (!success) return;

  conversionFormModal.close();
  successModal.open({
    title: editing ? 'Konversi Diperbarui' : 'Konversi Dibuat',
    message: `Konversi 1 ${units.value.find((unit) => unit.id === payload.from_unit_id)?.code ?? '?'} = ${payload.multiplier} ${units.value.find((unit) => unit.id === payload.to_unit_id)?.code ?? '?'} berhasil disimpan.`,
  });
  await reloadAll();
};

const handleDeleteUnit = (unit: Unit) => {
  unitStore.clearErrors();
  confirmModal.open({ kind: 'unit', id: unit.id, label: unit.code });
};

const handleDeleteConversion = (conversion: UnitConversion) => {
  unitStore.clearErrors();
  const from = units.value.find((unit) => unit.id === conversion.from_unit_id)?.code ?? '?';
  const to = units.value.find((unit) => unit.id === conversion.to_unit_id)?.code ?? '?';
  confirmModal.open({
    kind: 'conversion',
    id: conversion.id,
    label: `1 ${from} = ${Number(conversion.multiplier).toLocaleString('id-ID')} ${to}`,
  });
};

const executeDelete = async () => {
  const target = confirmModal.data.value;
  if (!target) return;

  const success =
    target.kind === 'unit'
      ? await unitStore.deleteUnit(target.id)
      : await unitStore.deleteConversion(target.id);

  confirmModal.close();

  if (!success) return; // errorMessage tampil di banner

  successModal.open({
    title: target.kind === 'unit' ? 'Satuan Dihapus' : 'Konversi Dihapus',
    message: `"${target.label}" berhasil dihapus.`,
  });
  await reloadAll();
};
</script>

<template>
  <div class="flex flex-col gap-6 pb-12">
    <!-- ========================================== -->
    <!-- PAGE HEADER                                -->
    <!-- ========================================== -->
    <div class="flex items-start justify-between flex-wrap gap-4">
      <div>
        <h1 class="text-2xl font-extrabold tracking-tight flex items-center gap-2">
          <svg class="w-6 h-6 text-primary" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M3 6l3 1m0 0l-3 9a5 5 0 006 0l-3-9m9 0l-3-9m3 9l3 9a5 5 0 006 0l-3-9m-6-1V4m0 2h4m-4 0H7" />
          </svg>
          Satuan &amp; Konversi
        </h1>
        <p class="text-text-secondary text-sm mt-1">
          Kelola master satuan, konversi global, dan konversi khusus per bahan.
        </p>
      </div>

      <button
        type="button"
        :disabled="addDisabled"
        :title="addDisabled ? 'Pilih bahan terlebih dahulu' : undefined"
        class="px-5 py-2.5 rounded-xl bg-primary text-white text-sm font-bold shadow hover:opacity-90 transition flex items-center gap-2 disabled:opacity-50 disabled:cursor-not-allowed outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
        @click="handleAdd"
      >
        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" />
        </svg>
        {{ addLabel }}
      </button>
    </div>

    <!-- ========================================== -->
    <!-- TABS                                       -->
    <!-- ========================================== -->
    <UnitTabs v-model="activeTab" />

    <!-- ========================================== -->
    <!-- ERROR BANNER                               -->
    <!-- ========================================== -->
    <div
      v-if="errorMessage"
      role="alert"
      class="p-4 rounded-2xl bg-error/5 border border-error/20 text-xs text-error flex items-start gap-3"
    >
      <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
      </svg>
      <span class="flex-1">{{ errorMessage }}</span>
      <button
        type="button"
        aria-label="Tutup pesan error"
        class="shrink-0 w-6 h-6 rounded-lg hover:bg-error/10 flex items-center justify-center outline-none focus-visible:ring-2 focus-visible:ring-error/40"
        @click="unitStore.clearErrors()"
      >
        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
        </svg>
      </button>
    </div>

    <!-- ========================================== -->
    <!-- AFFECTED VARIANTS (409 dari resep aktif)    -->
    <!-- ========================================== -->
    <AffectedVariantsAlert
      v-if="affectedVariants.length > 0"
      :variants="affectedVariants"
      title="Satuan atau konversi masih dipakai resep aktif"
      description="Perubahan ini ditolak. Sesuaikan resep varian berikut terlebih dahulu, lalu coba lagi."
    />

    <!-- ========================================== -->
    <!-- PANEL: SATUAN GLOBAL                       -->
    <!-- ========================================== -->
    <section
      v-show="activeTab === 'units'"
      id="unit-panel-units"
      role="tabpanel"
      aria-labelledby="unit-tab-units"
      tabindex="0"
      class="space-y-4 outline-none"
    >
      <div class="p-4 rounded-2xl bg-info/5 border border-info/20 text-xs text-info flex gap-3">
        <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
        </svg>
        <div>
          <strong class="block mb-0.5">Satuan tidak dapat dihapus saat masih dipakai.</strong>
          Bahan, konversi, atau riwayat stok yang mereferensikan satuan akan menolak penghapusan.
          Nonaktifkan satuan bila masih dibutuhkan riwayat.
        </div>
      </div>

      <!-- Filter -->
      <div class="glass rounded-3xl p-4 shadow-sm flex flex-wrap gap-3 items-center">
        <div class="relative flex-1 min-w-[220px]">
          <label for="unit-search" class="sr-only">Cari satuan</label>
          <svg class="absolute left-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-text-secondary pointer-events-none" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
          </svg>
          <input
            id="unit-search"
            v-model="unitSearch"
            type="search"
            placeholder="Cari kode atau nama satuan..."
            class="w-full pl-10 pr-4 py-2.5 rounded-xl bg-white/60 border border-white/70 text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
          />
        </div>

        <div class="relative min-w-[170px]">
          <label for="unit-dimension" class="sr-only">Filter dimensi</label>
          <select
            id="unit-dimension"
            v-model="unitDimension"
            class="w-full pl-4 pr-10 py-2.5 rounded-xl bg-white/60 border border-white/70 text-sm font-medium outline-none focus-visible:ring-2 focus-visible:ring-primary/30 appearance-none cursor-pointer"
          >
            <option value="">Semua Dimensi</option>
            <option v-for="option in UNIT_DIMENSION_OPTIONS" :key="option.value" :value="option.value">
              {{ option.label }}
            </option>
          </select>
          <svg class="absolute right-3 top-1/2 -translate-y-1/2 w-3.5 h-3.5 text-disabled pointer-events-none" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
          </svg>
        </div>

        <p class="text-xs text-text-secondary ml-auto" aria-live="polite">
          {{ filteredUnits.length }} dari {{ units.length }} satuan
        </p>
      </div>

      <!-- Table card -->
      <div class="glass rounded-3xl shadow-sm flex flex-col relative min-h-[300px] overflow-hidden">
        <UnitTable
          :units="filteredUnits"
          :is-loading="isLoading"
          :error-message="errorMessage"
          @edit="handleEditUnit"
          @delete="handleDeleteUnit"
          @retry="loadUnits"
        />
      </div>
    </section>

    <!-- ========================================== -->
    <!-- PANEL: KONVERSI GLOBAL                     -->
    <!-- ========================================== -->
    <section
      v-show="activeTab === 'global'"
      id="unit-panel-global"
      role="tabpanel"
      aria-labelledby="unit-tab-global"
      tabindex="0"
      class="space-y-4 outline-none"
    >
      <div class="p-4 rounded-2xl bg-info/5 border border-info/20 text-xs text-info flex gap-3">
        <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
        </svg>
        <div>
          <strong class="block mb-0.5">Ringkasan rantai membantu menangkap arah yang terbalik.</strong>
          Contoh: bila rantai menyatakan <span class="font-mono">1 KARTON = 12 KOTAK</span>, konversi
          <span class="font-mono">1 KOTAK = 12 KARTON</span> akan ditandai sebagai arah terbalik.
        </div>
      </div>

      <div class="glass rounded-3xl shadow-sm flex flex-col relative min-h-[300px] overflow-hidden">
        <ConversionTable
          :conversions="globalConversions"
          :units="units"
          :pool="globalConversions"
          :is-loading="isLoading"
          :error-message="errorMessage"
          empty-title="Belum ada konversi global"
          empty-hint="Tambahkan konversi seperti 1 KG = 1000 G agar bisa dipakai semua bahan."
          @edit="handleEditConversion"
          @delete="handleDeleteConversion"
          @retry="loadGlobalConversions"
        />
      </div>
    </section>

    <!-- ========================================== -->
    <!-- PANEL: KONVERSI PER BAHAN                  -->
    <!-- ========================================== -->
    <section
      v-show="activeTab === 'ingredient'"
      id="unit-panel-ingredient"
      role="tabpanel"
      aria-labelledby="unit-tab-ingredient"
      tabindex="0"
      class="space-y-4 outline-none"
    >
      <!-- Material selector -->
      <div class="glass rounded-3xl p-4 shadow-sm flex flex-wrap gap-3 items-end">
        <div class="relative flex-1 min-w-[240px]">
          <label for="conversion-material" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
            Bahan
          </label>
          <select
            id="conversion-material"
            v-model="selectedMaterialId"
            class="w-full pl-4 pr-10 py-2.5 rounded-xl bg-white/60 border border-white/70 text-sm font-medium outline-none focus-visible:ring-2 focus-visible:ring-primary/30 appearance-none cursor-pointer"
          >
            <option value="">-- Pilih bahan --</option>
            <option v-for="option in materialOptions" :key="option.value" :value="option.value">
              {{ option.label }} — {{ option.sku }}
            </option>
          </select>
          <svg class="absolute right-3 bottom-3 w-3.5 h-3.5 text-disabled pointer-events-none" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
          </svg>
        </div>

        <div v-if="materialBaseUnit" class="px-4 py-2.5 rounded-xl bg-primary/10 text-primary text-xs font-bold">
          Satuan dasar: <span class="font-mono">{{ materialBaseUnit.code }}</span>
        </div>
      </div>

      <!-- Belum pilih bahan -->
      <div
        v-if="selectedMaterialId === ''"
        class="glass rounded-3xl p-12 shadow-sm text-center"
      >
        <div class="inline-flex items-center justify-center w-14 h-14 rounded-2xl bg-primary/10 text-primary mb-3">
          <svg class="w-7 h-7" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4" />
          </svg>
        </div>
        <p class="text-sm font-bold">Pilih bahan terlebih dahulu</p>
        <p class="text-xs text-text-secondary mt-1">
          Konversi per bahan dipakai untuk satuan yang hanya berlaku pada bahan tersebut.
        </p>
      </div>

      <!-- Table -->
      <div v-else class="glass rounded-3xl shadow-sm flex flex-col relative min-h-[300px] overflow-hidden">
        <ConversionTable
          :conversions="ingredientConversions"
          :units="units"
          :pool="ingredientPool"
          :base-unit-id="materialBaseUnit?.id ?? null"
          :is-loading="isLoading"
          :error-message="errorMessage"
          :empty-title="`Belum ada konversi khusus ${selectedMaterial?.label ?? 'bahan ini'}`"
          empty-hint="Aturan global tetap berlaku. Tambahkan konversi di sini hanya bila bahan ini butuh pengali berbeda."
          @edit="handleEditConversion"
          @delete="handleDeleteConversion"
          @retry="loadIngredientTab"
        />
      </div>
    </section>

    <!-- ========================================== -->
    <!-- FORM MODALS                                -->
    <!-- ========================================== -->
    <UnitFormModal
      :is-open="unitFormModal.isOpen.value"
      :is-loading="isLoading"
      :unit-to-edit="unitFormModal.data.value"
      :errors="validationErrors"
      :affected-variants="affectedVariants"
      @close="unitFormModal.close()"
      @submit="handleUnitSubmit"
    />

    <ConversionFormModal
      :is-open="conversionFormModal.isOpen.value"
      :is-loading="isLoading"
      :scope="activeTab === 'ingredient' ? 'ingredient' : 'global'"
      :ingredient="
        activeTab === 'ingredient' && selectedMaterial
          ? { id: selectedMaterial.value, name: selectedMaterial.label }
          : null
      "
      :conversion-to-edit="conversionFormModal.data.value"
      :units="units"
      :pool="activeTab === 'ingredient' ? ingredientPool : globalConversions"
      :base-unit-id="activeTab === 'ingredient' ? materialBaseUnit?.id ?? null : null"
      :errors="validationErrors"
      :affected-variants="affectedVariants"
      @close="conversionFormModal.close()"
      @submit="handleConversionSubmit"
    />

    <!-- ========================================== -->
    <!-- CONFIRM DELETE                             -->
    <!-- ========================================== -->
    <ConfirmModal
      :is-open="confirmModal.isOpen.value"
      :title="confirmTitle"
      :message="confirmMessage"
      confirm-text="Ya, Hapus"
      theme="danger"
      :is-loading="isLoading"
      @close="confirmModal.close()"
      @confirm="executeDelete"
    />

    <!-- ========================================== -->
    <!-- SUCCESS MODAL                              -->
    <!-- ========================================== -->
    <SuccessModal
      :is-open="successModal.isOpen.value"
      :title="successModal.data.value?.title || ''"
      :message="successModal.data.value?.message || ''"
      close-text="Selesai"
      @close="successModal.close()"
    />
  </div>
</template>
