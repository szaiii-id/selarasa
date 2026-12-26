<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAuthStore } from '@/shared/stores/authStore';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import InventoryReportWorkspace from '@/features/reports/inventory/components/InventoryReportWorkspace.vue';
import type { InventoryReportTab } from '@shared/types/report';

const TABS = ['ringkasan', 'opname', 'variance', 'waste', 'kartu-stok'] as const;

const TAB_META: Record<InventoryReportTab, { label: string; description: string }> = {
  ringkasan: {
    label: 'Ringkasan Mutasi',
    description: 'Mutasi masuk, keluar, penyesuaian, dan koreksi per bahan.',
  },
  opname: {
    label: 'Opname & Penyesuaian',
    description: 'Mutasi ADJUSTMENT/MANUAL_ADJUST dengan selisih sistem dan aktual.',
  },
  variance: {
    label: 'Variansi BOM',
    description: 'Theoretical vs actual usage per bahan dengan sumber resep saat ini.',
  },
  waste: {
    label: 'Waste & Shrinkage',
    description: 'Barang rusak, reversal, rasio waste, dan pemicu utama.',
  },
  'kartu-stok': {
    label: 'Kartu Stok',
    description: 'Riwayat kronologis satu bahan dengan saldo berjalan.',
  },
};

const normalizeTab = (raw: unknown): InventoryReportTab => {
  const value = Array.isArray(raw) ? raw[0] : raw;
  return typeof value === 'string' && (TABS as readonly string[]).includes(value)
    ? (value as InventoryReportTab)
    : 'ringkasan';
};

const normalizeMaterialId = (raw: unknown): number | null => {
  const value = Array.isArray(raw) ? raw[0] : raw;
  if (typeof value !== 'string' && typeof value !== 'number') return null;
  const parsed = Number(value);
  return Number.isInteger(parsed) && parsed > 0 ? parsed : null;
};

const route = useRoute();
const router = useRouter();
const authStore = useAuthStore();
const outletStore = useActiveOutletStore();

const activeTab = ref<InventoryReportTab>(normalizeTab(route.query.tab));
const rawMaterialId = ref<number | null>(normalizeMaterialId(route.query.raw_material_id));

const activeOutletId = computed(() => outletStore.activeOutletId);
const activeOutlet = computed(() => outletStore.activeOutlet);
const role = computed(() => authStore.user?.role ?? null);
const isAdmin = computed(() => role.value === 'admin');
const isOutletInactive = computed(
  () => activeOutlet.value !== null && !activeOutlet.value.is_active,
);

const outletLabel = computed(() => {
  const outlet = activeOutlet.value;
  return outlet ? `${outlet.code} — ${outlet.name}` : 'Belum ada outlet aktif';
});

const canonicalQuery = (
  tab: InventoryReportTab,
  materialId: number | null,
): Record<string, string | number> => {
  const query: Record<string, string | number> = { tab };
  if (tab === 'kartu-stok' && materialId !== null) {
    query.raw_material_id = materialId;
  }
  return query;
};

const syncQuery = (
  tab: InventoryReportTab,
  materialId: number | null = rawMaterialId.value,
): void => {
  const rawTab = route.query.tab;
  const hasCanonicalTab =
    typeof rawTab === 'string' && (TABS as readonly string[]).includes(rawTab);
  const currentTab = normalizeTab(rawTab);
  const nextMaterial = tab === 'kartu-stok' ? materialId : null;
  const rawMaterial = route.query.raw_material_id;
  const materialMatches =
    nextMaterial === null
      ? rawMaterial === undefined
      : normalizeMaterialId(rawMaterial) === nextMaterial;

  if (hasCanonicalTab && currentTab === tab && materialMatches) return;

  void router.replace({
    path: route.path,
    query: canonicalQuery(tab, nextMaterial),
  });
};

watch(
  () => route.query.tab,
  (raw) => {
    activeTab.value = normalizeTab(raw);
  },
);

watch(
  () => route.query.raw_material_id,
  (raw) => {
    rawMaterialId.value = normalizeMaterialId(raw);
  },
);

onMounted(() => {
  syncQuery(activeTab.value, rawMaterialId.value);
});

const selectTab = (tab: InventoryReportTab): void => {
  activeTab.value = tab;
  if (tab !== 'kartu-stok') rawMaterialId.value = null;
  syncQuery(tab, rawMaterialId.value);
};

const handleOpenStockCard = (materialId: number): void => {
  activeTab.value = 'kartu-stok';
  rawMaterialId.value = materialId;
  syncQuery('kartu-stok', materialId);
};

const handleRawMaterialUpdate = (materialId: number | null): void => {
  rawMaterialId.value = materialId;
  if (activeTab.value === 'kartu-stok') {
    syncQuery('kartu-stok', materialId);
  }
};
</script>

<template>
  <div class="flex flex-col gap-6 pb-12">
    <header class="flex flex-wrap items-start justify-between gap-4 rounded-3xl border border-custom-border bg-surface p-6 shadow-sm">
      <div>
        <h1 class="text-2xl font-bold text-text-primary">Laporan Inventory</h1>
        <p class="mt-1 max-w-2xl text-sm text-text-secondary">
          Ringkasan mutasi, opname, waste, dan kartu stok bahan untuk outlet aktif.
        </p>
      </div>
      <div class="text-right">
        <span
          data-testid="inventory-active-outlet"
          class="inline-flex items-center gap-2 rounded-full bg-primary/10 px-3 py-1 text-xs font-bold text-primary"
        >
          {{ outletLabel }}
          <span v-if="isOutletInactive" class="rounded-full bg-error/10 px-2 py-0.5 text-[10px] text-error">
            Nonaktif
          </span>
        </span>
        <p class="mt-1 text-[10px] text-text-secondary">
          {{ isAdmin ? 'Mode admin' : role === 'manager' ? 'Mode manager' : 'Mode staf inventory' }}
        </p>
      </div>
    </header>

    <p
      v-if="isOutletInactive && isAdmin"
      data-testid="inventory-outlet-inactive-notice"
      role="status"
      class="rounded-2xl border border-warning/30 bg-warning/10 p-3 text-xs font-semibold text-warning"
    >
      Outlet {{ outletLabel }} sedang nonaktif. Mode audit baca saja: data tetap dapat dilihat dan
      diekspor.
    </p>

    <nav
      class="flex flex-wrap gap-2 rounded-2xl border border-custom-border bg-surface p-1.5"
      role="tablist"
      aria-label="Tab laporan inventory"
    >
      <button
        v-for="tab in TABS"
        :key="tab"
        type="button"
        role="tab"
        :data-tab="tab"
        :aria-selected="activeTab === tab"
        class="flex-1 rounded-xl px-4 py-3 text-sm font-semibold transition-colors"
        :class="
          activeTab === tab
            ? 'bg-primary text-white shadow-md'
            : 'text-text-secondary hover:bg-white/50 hover:text-text-primary'
        "
        @click="selectTab(tab)"
      >
        {{ TAB_META[tab].label }}
      </button>
    </nav>

    <p class="text-xs text-text-secondary">{{ TAB_META[activeTab].description }}</p>

    <InventoryReportWorkspace
      :key="activeOutletId ?? 'no-outlet'"
      :active-tab="activeTab"
      :raw-material-id="rawMaterialId"
      :role="role"
      @open-stock-card="handleOpenStockCard"
      @update:raw-material-id="handleRawMaterialUpdate"
    />
  </div>
</template>
