<script setup lang="ts">
import { computed, onMounted, ref, watch, type Component } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAuthStore } from '@/shared/stores/authStore';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import CatalogSettingsForm from '@/features/settings/outlet/components/CatalogSettingsForm.vue';
import ReconciliationSettingsForm from '@/features/settings/outlet/components/ReconciliationSettingsForm.vue';
import PaymentSettingsForm from '@/features/settings/outlet/components/PaymentSettingsForm.vue';
import DiningSettingsForm from '@/features/settings/outlet/components/DiningSettingsForm.vue';

const TABS = ['katalog', 'rekonsiliasi', 'pembayaran', 'dining'] as const;
type OutletSettingsTab = (typeof TABS)[number];

interface TabMeta {
  label: string;
  description: string;
}

const TAB_META: Record<OutletSettingsTab, TabMeta> = {
  katalog: {
    label: 'Katalog',
    description: 'Target food cost untuk perhitungan margin varian.',
  },
  rekonsiliasi: {
    label: 'Rekonsiliasi',
    description: 'Kebijakan blind close, ambang selisih, dan approval kas keluar.',
  },
  pembayaran: {
    label: 'Pembayaran',
    description: 'Pembulatan tunai, metode bayar aktif, referensi, dan limit split.',
  },
  dining: {
    label: 'Dining',
    description: 'Kebijakan Open Bill: stock soft-check, reprint PIN, dan hold order.',
  },
};

const TAB_COMPONENTS: Record<OutletSettingsTab, Component> = {
  katalog: CatalogSettingsForm,
  rekonsiliasi: ReconciliationSettingsForm,
  pembayaran: PaymentSettingsForm,
  dining: DiningSettingsForm,
};

const route = useRoute();
const router = useRouter();
const authStore = useAuthStore();
const outletStore = useActiveOutletStore();

const normalizeTab = (raw: unknown): OutletSettingsTab => {
  const value = Array.isArray(raw) ? raw[0] : raw;
  return typeof value === 'string' && (TABS as readonly string[]).includes(value)
    ? (value as OutletSettingsTab)
    : 'katalog';
};

const activeTab = ref<OutletSettingsTab>(normalizeTab(route.query.tab));

watch(
  () => route.query.tab,
  (raw) => {
    activeTab.value = normalizeTab(raw);
  },
);

const syncQuery = (tab: OutletSettingsTab): void => {
  if (route.query.tab === tab) return;
  void router.replace({ path: route.path, query: { ...route.query, tab } });
};

onMounted(() => {
  syncQuery(activeTab.value);
});

const selectTab = (tab: OutletSettingsTab): void => {
  activeTab.value = tab;
  syncQuery(tab);
};

const activeOutletId = computed(() => outletStore.activeOutletId);
const activeOutlet = computed(() => outletStore.activeOutlet);
const role = computed(() => authStore.user?.role ?? '');

const isOutletInactive = computed(
  () => activeOutlet.value !== null && !activeOutlet.value.is_active,
);
const canEdit = computed(() => role.value === 'admin' && !isOutletInactive.value);
const activeComponent = computed(() => TAB_COMPONENTS[activeTab.value]);
const activeTabMeta = computed(() => TAB_META[activeTab.value]);

const outletLabel = computed(() => {
  const outlet = activeOutlet.value;
  if (!outlet) return null;
  return `${outlet.code} — ${outlet.name}`;
});
</script>

<template>
  <div class="flex flex-col gap-6 pb-12">
    <header class="flex flex-col gap-3 rounded-3xl border border-custom-border bg-surface p-6 shadow-sm">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 class="text-2xl font-bold text-text-primary">Pengaturan Outlet</h1>
          <p class="mt-1 max-w-2xl text-sm text-text-secondary">
            Satu tempat untuk pengaturan operasional outlet aktif: target food cost,
            rekonsiliasi kas, pembayaran, dan Open Bill.
          </p>
        </div>
        <div class="text-right">
          <span
            v-if="outletLabel"
            class="inline-flex items-center gap-2 rounded-full bg-primary/10 px-3 py-1 text-xs font-bold text-primary"
            data-testid="active-outlet-label"
          >
            {{ outletLabel }}
            <span v-if="isOutletInactive" class="rounded-full bg-error/10 px-2 py-0.5 text-[10px] text-error">
              Nonaktif
            </span>
          </span>
          <span v-else class="text-xs text-text-secondary">Belum ada outlet aktif</span>
          <p class="mt-1 text-[10px] text-text-secondary">
            {{ canEdit ? 'Mode admin: dapat mengubah.' : 'Mode baca saja.' }}
          </p>
        </div>
      </div>

      <p
        v-if="isOutletInactive"
        role="status"
        data-testid="outlet-inactive-banner"
        class="rounded-2xl border border-warning/30 bg-warning/10 p-3 text-xs font-semibold text-warning"
      >
        Outlet {{ outletLabel }} sedang nonaktif. Semua pengaturan dipaksa baca saja
        (perubahan ditolak backend dengan 409 outlet_inactive).
      </p>
    </header>

    <nav
      class="flex flex-wrap gap-2 rounded-2xl border border-custom-border bg-surface p-1.5"
      role="tablist"
      aria-label="Tab pengaturan outlet"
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

    <div class="space-y-4">
      <p class="text-xs text-text-secondary">{{ activeTabMeta.description }}</p>

      <component
        :is="activeComponent"
        :key="activeOutletId"
        :can-edit="canEdit"
        :outlet-inactive="isOutletInactive"
      />

      <aside
        v-if="activeTab === 'katalog'"
        data-testid="outlet-settings-notes"
        class="space-y-2 rounded-2xl border border-custom-border bg-surface/60 p-4 text-xs text-text-secondary"
      >
        <p>
          <strong class="text-text-primary">Pajak, service charge, komisi, dan tax-inclusive per channel</strong>
          tidak diatur di sini; kelola di
          <RouterLink
            to="/catalog/sales-channels"
            class="font-semibold text-primary underline-offset-2 hover:underline"
          >
            Sales Channels
          </RouterLink>.
        </p>
        <p>
          <strong class="text-text-primary">Profil outlet (kode, nama, zona waktu)</strong>
          dikelola di
          <RouterLink
            v-if="role === 'admin'"
            to="/outlets"
            class="font-semibold text-primary underline-offset-2 hover:underline"
          >
            Outlet Management
          </RouterLink>
          <span v-else>Outlet Management (khusus admin)</span>.
        </p>
      </aside>
    </div>
  </div>
</template>
