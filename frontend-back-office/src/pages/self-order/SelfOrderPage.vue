<script setup lang="ts">
import { computed, onMounted, ref, watch, type Component } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAuthStore } from '@/shared/stores/authStore';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import SelfOrderTablesTab from '@/features/self-order/components/SelfOrderTablesTab.vue';
import SelfOrderSettingsTab from '@/features/self-order/components/SelfOrderSettingsTab.vue';
import SelfOrderHistoryTab from '@/features/self-order/components/SelfOrderHistoryTab.vue';
import QrTokenModal from '@/features/self-order/components/QrTokenModal.vue';
import type { GeneratedQr } from '@/features/self-order/types/selfOrder';

const TABS = ['meja', 'pengaturan', 'riwayat'] as const;
type SelfOrderTab = (typeof TABS)[number];

interface QrModalState {
  tableLabel: string;
  publicUrl: string;
  issuedAt: string | null;
}

const TAB_META: Record<SelfOrderTab, { label: string; description: string }> = {
  meja: {
    label: 'Meja & QR',
    description: 'Generate, cetak, dan nonaktifkan QR meja.',
  },
  pengaturan: {
    label: 'Pengaturan',
    description: 'Aktif/nonaktif, channel harga, dan batas request tamu.',
  },
  riwayat: {
    label: 'Riwayat Request',
    description: 'Audit request Self Order dan hasil konfirmasi kasir.',
  },
};

const TAB_COMPONENTS: Record<SelfOrderTab, Component> = {
  meja: SelfOrderTablesTab,
  pengaturan: SelfOrderSettingsTab,
  riwayat: SelfOrderHistoryTab,
};

const route = useRoute();
const router = useRouter();
const authStore = useAuthStore();
const outletStore = useActiveOutletStore();

const normalizeTab = (raw: unknown): SelfOrderTab => {
  const value = Array.isArray(raw) ? raw[0] : raw;
  return typeof value === 'string' && (TABS as readonly string[]).includes(value)
    ? (value as SelfOrderTab)
    : 'meja';
};

const activeTab = ref<SelfOrderTab>(normalizeTab(route.query.tab));
const qrModal = ref<QrModalState | null>(null);

watch(
  () => route.query.tab,
  (raw) => {
    activeTab.value = normalizeTab(raw);
  },
);

const syncQuery = (tab: SelfOrderTab): void => {
  if (route.query.tab === tab) return;
  void router.replace({ path: route.path, query: { ...route.query, tab } });
};

onMounted(() => {
  syncQuery(activeTab.value);
});

const selectTab = (tab: SelfOrderTab): void => {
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

const outletLabel = computed(() => {
  const outlet = activeOutlet.value;
  return outlet ? `${outlet.code} — ${outlet.name}` : null;
});

const onQrIssued = (payload: { tableLabel: string; qr: GeneratedQr }): void => {
  qrModal.value = {
    tableLabel: payload.tableLabel,
    publicUrl: payload.qr.public_url,
    issuedAt: payload.qr.issued_at,
  };
};

const closeQrModal = (): void => {
  qrModal.value = null;
};
</script>

<template>
  <div class="flex flex-col gap-6 pb-12">
    <header class="flex flex-col gap-3 rounded-3xl border border-custom-border bg-surface p-6 shadow-sm">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 class="text-2xl font-black text-text-primary">Self Order QR</h1>
          <p class="mt-1 max-w-2xl text-sm text-text-secondary">
            Kelola QR pemesanan mandiri per meja, pengaturan outlet, dan riwayat request tamu.
            Pesanan tamu masuk antrean kasir POS sebelum dikirim ke Open Bill dan dapur.
          </p>
        </div>
        <div class="text-right">
          <span
            v-if="outletLabel"
            class="inline-flex items-center gap-2 rounded-full bg-primary/10 px-3 py-1 text-xs font-bold text-primary"
            data-testid="self-order-outlet-label"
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
        data-testid="self-order-outlet-inactive-banner"
        class="rounded-2xl border border-warning/30 bg-warning/10 p-3 text-xs font-semibold text-warning"
      >
        Outlet {{ outletLabel }} sedang nonaktif. Semua data Self Order hanya dapat dibaca dan
        perubahan ditolak backend dengan 409 outlet_inactive.
      </p>
    </header>

    <nav
      class="flex flex-wrap gap-2 rounded-2xl border border-custom-border bg-surface p-1.5"
      role="tablist"
      aria-label="Tab Self Order"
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

    <p class="text-xs text-text-secondary" data-testid="self-order-tab-description">
      {{ TAB_META[activeTab].description }}
    </p>

    <div :key="activeOutletId ?? 'none'">
      <component
        :is="activeComponent"
        :can-edit="canEdit"
        :outlet-inactive="isOutletInactive"
        @qr-issued="onQrIssued"
      />
    </div>

    <QrTokenModal
      :open="qrModal !== null"
      :table-label="qrModal?.tableLabel ?? ''"
      :public-url="qrModal?.publicUrl ?? ''"
      :issued-at="qrModal?.issuedAt ?? null"
      @close="closeQrModal"
    />
  </div>
</template>
