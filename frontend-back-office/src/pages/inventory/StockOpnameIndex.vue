<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { storeToRefs } from 'pinia';
import { useAuthStore } from '@/shared/stores/authStore';
import { useStockOpnameStore } from '@/features/inventory/opnames/stores/stockOpnameStore';
import type { StockOpname, StockOpnameScope } from '@/features/inventory/opnames/types/stockOpname';

const router = useRouter();
const authStore = useAuthStore();
const store = useStockOpnameStore();
const { opnames, meta, materials, isLoading, isSaving, errorMessage, validationErrors } =
  storeToRefs(store);

const statusFilter = ref('');
const search = ref('');
const showCreate = ref(false);
const scopeType = ref<StockOpnameScope>('full');
const categoryId = ref<number | ''>('');
const selectedMaterialIds = ref<number[]>([]);
const notes = ref('');
const isBlindCount = ref(true);

const isInventory = computed(() => authStore.user?.role === 'inventory');
const categories = computed(() => {
  const map = new Map<number, string>();
  materials.value.forEach((material) => {
    if (material.category_id && material.category) {
      map.set(material.category_id, material.category.name);
    }
  });
  return [...map.entries()].map(([id, name]) => ({ id, name }));
});

const statusClass = (status: StockOpname['status']): string => {
  if (status === 'posted') return 'bg-success/10 text-success';
  if (status === 'cancelled') return 'bg-error/10 text-error';
  if (status === 'submitted') return 'bg-warning/10 text-warning';
  if (status === 'in_progress') return 'bg-info/10 text-info';
  return 'bg-text-disabled/10 text-text-secondary';
};

const load = async (): Promise<void> => {
  await store.fetchList({
    ...(statusFilter.value ? { status: statusFilter.value } : {}),
    ...(search.value.trim() ? { search: search.value.trim() } : {}),
  });
};

const openCreate = async (): Promise<void> => {
  store.clearErrors();
  showCreate.value = true;
  if (materials.value.length === 0) await store.loadLookups();
};

const toggleMaterial = (id: number): void => {
  selectedMaterialIds.value = selectedMaterialIds.value.includes(id)
    ? selectedMaterialIds.value.filter((value) => value !== id)
    : [...selectedMaterialIds.value, id];
};

const submitCreate = async (): Promise<void> => {
  const metaPayload: Record<string, unknown> =
    scopeType.value === 'category'
      ? { category_ids: categoryId.value === '' ? [] : [categoryId.value] }
      : scopeType.value === 'selected'
        ? { raw_material_ids: selectedMaterialIds.value }
        : {};

  const created = await store.create({
    scope_type: scopeType.value,
    ...(Object.keys(metaPayload).length > 0 ? { scope_meta: metaPayload } : {}),
    notes: notes.value.trim() || null,
    ...(isInventory.value ? {} : { is_blind_count: isBlindCount.value }),
  });

  if (created) {
    showCreate.value = false;
    await router.push({ name: 'InventoryStockOpnameDetail', params: { id: created.id } });
  }
};

const openDetail = (opname: StockOpname): void => {
  void router.push({ name: 'InventoryStockOpnameDetail', params: { id: opname.id } });
};

onMounted(() => {
  void load();
});
</script>

<template>
  <div class="flex flex-col gap-5 pb-12">
    <header class="flex flex-wrap items-start justify-between gap-4 rounded-3xl border border-custom-border bg-surface p-6 shadow-sm">
      <div>
        <h1 class="text-2xl font-bold text-text-primary">Stock Opname</h1>
        <p class="mt-1 text-sm text-text-secondary">
          Hitung fisik bahan per outlet dengan snapshot saldo dan alur persetujuan.
        </p>
      </div>
      <button
        type="button"
        class="rounded-xl bg-primary px-4 py-2.5 text-sm font-bold text-surface"
        @click="openCreate"
      >
        + Sesi Opname
      </button>
    </header>

    <div
      v-if="errorMessage"
      role="alert"
      class="rounded-2xl border border-error/30 bg-error/5 p-4 text-xs font-semibold text-error"
    >
      {{ errorMessage }}
      <span v-if="validationErrors" class="mt-1 block font-normal">
        {{ Object.values(validationErrors).flat().join(' ') }}
      </span>
    </div>

    <section
      v-if="showCreate"
      class="space-y-4 rounded-2xl border border-custom-border bg-surface p-4"
      aria-label="Buat sesi stock opname"
    >
      <div class="flex items-center justify-between">
        <h2 class="text-sm font-bold">Sesi Baru</h2>
        <button type="button" class="text-xs text-text-secondary" @click="showCreate = false">
          Tutup
        </button>
      </div>
      <div class="grid gap-3 md:grid-cols-3">
        <label class="text-xs font-semibold text-text-secondary">
          Cakupan
          <select v-model="scopeType" class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2">
            <option value="full">Semua bahan aktif</option>
            <option value="category">Per kategori</option>
            <option value="selected">Pilih bahan</option>
          </select>
        </label>
        <label v-if="scopeType === 'category'" class="text-xs font-semibold text-text-secondary">
          Kategori
          <select v-model="categoryId" class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2">
            <option value="">Pilih kategori</option>
            <option v-for="category in categories" :key="category.id" :value="category.id">
              {{ category.name }}
            </option>
          </select>
        </label>
        <label v-if="!isInventory" class="flex items-end gap-2 pb-2 text-xs font-semibold text-text-secondary">
          <input v-model="isBlindCount" type="checkbox" />
          Blind count (sembunyikan sistem saat hitung)
        </label>
      </div>
      <div v-if="scopeType === 'selected'" class="max-h-56 overflow-y-auto rounded-xl border border-custom-border p-2">
        <p v-if="materials.length === 0" class="p-2 text-xs text-text-secondary">Memuat bahan...</p>
        <label
          v-for="material in materials"
          :key="material.id"
          class="flex cursor-pointer items-center gap-2 rounded-lg px-2 py-1.5 text-xs hover:bg-white/50"
        >
          <input
            type="checkbox"
            :checked="selectedMaterialIds.includes(material.id)"
            @change="toggleMaterial(material.id)"
          />
          <span>{{ material.sku }} — {{ material.name }}</span>
        </label>
      </div>
      <label class="block text-xs font-semibold text-text-secondary">
        Catatan
        <textarea v-model="notes" rows="2" class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2" />
      </label>
      <button
        type="button"
        class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-50"
        :disabled="isSaving"
        @click="submitCreate"
      >
        {{ isSaving ? 'Menyimpan...' : 'Buat Sesi' }}
      </button>
    </section>

    <section class="flex flex-wrap items-end gap-3 rounded-2xl border border-white/60 bg-white/40 p-4">
      <label class="text-[11px]">
        <span class="font-semibold text-text-secondary">Status</span>
        <select v-model="statusFilter" class="mt-1 block rounded-xl border border-custom-border bg-surface px-3 py-1.5">
          <option value="">Semua status</option>
          <option value="draft">draft</option>
          <option value="in_progress">in_progress</option>
          <option value="submitted">submitted</option>
          <option value="posted">posted</option>
          <option value="cancelled">cancelled</option>
        </select>
      </label>
      <label class="min-w-48 flex-1 text-[11px]">
        <span class="font-semibold text-text-secondary">Cari nomor opname</span>
        <input
          v-model="search"
          class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-1.5"
          placeholder="OPN-..."
          @keyup.enter="load"
        />
      </label>
      <button type="button" class="rounded-xl bg-primary px-4 py-2 text-[11px] font-bold text-surface" @click="load">
        Terapkan
      </button>
    </section>

    <p v-if="isLoading" class="py-6 text-center text-xs text-text-secondary">Memuat sesi opname...</p>

    <section v-else class="overflow-x-auto rounded-2xl border border-white/60 bg-white/40">
      <table class="w-full min-w-[820px] text-left text-xs">
        <thead class="border-b border-custom-border bg-background/60 text-[9px] uppercase text-text-secondary">
          <tr>
            <th class="px-4 py-2">Nomor</th>
            <th class="px-4 py-2">Status</th>
            <th class="px-4 py-2">Cakupan</th>
            <th class="px-4 py-2 text-right">Item</th>
            <th class="px-4 py-2 text-right">Terhitung</th>
            <th class="px-4 py-2">Dibuat</th>
            <th class="px-4 py-2" />
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="opname in opnames"
            :key="opname.id"
            data-testid="opname-row"
            class="border-b border-custom-border/40 last:border-0"
          >
            <td class="px-4 py-2 font-mono font-semibold">{{ opname.opname_number }}</td>
            <td class="px-4 py-2">
              <span class="rounded-full px-2 py-0.5 text-[9px] font-bold" :class="statusClass(opname.status)">
                {{ opname.status }}
              </span>
            </td>
            <td class="px-4 py-2">{{ opname.scope_type }}</td>
            <td class="px-4 py-2 text-right tabular-nums">{{ opname.items_count ?? 0 }}</td>
            <td class="px-4 py-2 text-right tabular-nums">{{ opname.counted_items_count ?? 0 }}</td>
            <td class="px-4 py-2">{{ opname.created_at ?? '—' }}</td>
            <td class="px-4 py-2 text-right">
              <button
                type="button"
                class="rounded-lg border border-custom-border px-3 py-1.5 text-[11px] font-semibold hover:bg-white/60"
                @click="openDetail(opname)"
              >
                Buka
              </button>
            </td>
          </tr>
        </tbody>
      </table>
      <p v-if="opnames.length === 0" class="p-8 text-center text-xs text-text-secondary">
        Belum ada sesi stock opname.
      </p>
    </section>

    <p class="text-[11px] text-text-secondary">
      Halaman {{ meta.current_page }} dari {{ meta.last_page }} · {{ meta.total }} sesi
    </p>
  </div>
</template>
