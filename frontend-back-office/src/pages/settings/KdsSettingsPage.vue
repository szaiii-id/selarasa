<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useAuthStore } from '@/shared/stores/authStore';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import { useKdsStore } from '@/features/kds/stores/kdsStore';
import { printingApi } from '@/features/printing/api/printingApi';
import { catalogCategoryApi } from '@/features/catalog/categories/api/catalogCategoryApi';
import { catalogProductApi } from '@/features/catalog/products/api/catalogProductApi';
import KdsStationFormModal from '@/features/kds/components/KdsStationFormModal.vue';
import KdsRoutingEditor from '@/features/kds/components/KdsRoutingEditor.vue';
import ConfirmModal from '@shared/components/ConfirmModal.vue';
import type {
  KdsStation,
  KdsStationRole,
  KdsStationRoutePayload,
} from '@shared/types/kds';
import type { OutletPrinter } from '@shared/types/printing';

const authStore = useAuthStore();
const outletStore = useActiveOutletStore();
const store = useKdsStore();

const printers = ref<OutletPrinter[]>([]);
const categories = ref<Array<{ id: number; name: string }>>([]);
const products = ref<Array<{ id: number; name: string; sku?: string }>>([]);

const stationModalOpen = ref(false);
const editingStation = ref<KdsStation | null>(null);
const deletingStation = ref<KdsStation | null>(null);
const detachStation = ref<KdsStation | null>(null);
const notice = ref<string | null>(null);

const ROLE_LABELS: Record<KdsStationRole, string> = {
  kitchen: 'Kitchen',
  bar: 'Bar',
  checker: 'Checker',
};

const activeOutletId = computed(() => outletStore.activeOutletId);
const activeOutlet = computed(() => outletStore.activeOutlet);
const isOutletInactive = computed(
  () => activeOutlet.value !== null && !activeOutlet.value.is_active,
);
const canEdit = computed(
  () =>
    !!authStore.user &&
    ['admin', 'manager'].includes(authStore.user.role) &&
    !isOutletInactive.value,
);

const outletLabel = computed(() => {
  const outlet = activeOutlet.value;
  return outlet ? `${outlet.code} — ${outlet.name}` : null;
});

const activeStations = computed(() =>
  store.stations.filter((station) => station.is_active),
);

const loadOptions = async (): Promise<void> => {
  const [printerResult, categoryResult, productResult] = await Promise.allSettled([
    printingApi.listPrinters(),
    catalogCategoryApi.getCategories({ all: 'true' }),
    catalogProductApi.getProducts({ per_page: 100 }),
  ]);

  if (printerResult.status === 'fulfilled') {
    printers.value = printerResult.value.data.data;
  }
  if (categoryResult.status === 'fulfilled') {
    const payload = categoryResult.value.data as { data?: Array<{ id: number; name: string }> };
    categories.value = Array.isArray(payload.data) ? payload.data : [];
  }
  if (productResult.status === 'fulfilled') {
    const payload = productResult.value.data as {
      data?: Array<{ id: number; name: string; sku?: string }>;
    };
    products.value = Array.isArray(payload.data) ? payload.data : [];
  }
};

const loadAll = async (): Promise<void> => {
  notice.value = null;
  store.resetFeedback();
  stationModalOpen.value = false;
  editingStation.value = null;
  deletingStation.value = null;
  detachStation.value = null;

  await Promise.all([store.loadStations(), store.loadRoutes(), loadOptions()]);
};

const openCreateStation = (): void => {
  if (!canEdit.value) return;
  editingStation.value = null;
  store.resetFeedback();
  stationModalOpen.value = true;
};

const openEditStation = (station: KdsStation): void => {
  if (!canEdit.value) return;
  editingStation.value = station;
  store.resetFeedback();
  stationModalOpen.value = true;
};

const onStationSaved = async (): Promise<void> => {
  stationModalOpen.value = false;
  editingStation.value = null;
  notice.value = 'Stasiun KDS disimpan.';
  await Promise.all([store.loadStations(), store.loadRoutes()]);
};

const confirmDeleteStation = async (): Promise<void> => {
  const station = deletingStation.value;
  if (!station) return;

  const result = await store.deleteStation(station, false);
  if (result === 'ok') {
    deletingStation.value = null;
    notice.value = 'Stasiun KDS dinonaktifkan.';
    await Promise.all([store.loadStations(), store.loadRoutes()]);
    return;
  }

  if (result === 'in_use') {
    deletingStation.value = null;
    detachStation.value = station;
  }
};

const confirmDetachAndDelete = async (): Promise<void> => {
  const station = detachStation.value;
  if (!station) return;

  const result = await store.deleteStation(station, true);
  if (result === 'ok') {
    detachStation.value = null;
    notice.value = 'Stasiun dinonaktifkan dan routing terkait dilepas.';
    await Promise.all([store.loadStations(), store.loadRoutes()]);
    return;
  }

  detachStation.value = null;
};

const saveRoutes = async (routes: KdsStationRoutePayload[]): Promise<void> => {
  const ok = await store.saveRoutes(routes);
  if (ok) {
    notice.value = 'Routing KDS disimpan.';
    await store.loadStations();
  }
};

watch(activeOutletId, () => {
  void loadAll();
});

onMounted(() => {
  void loadAll();
});
</script>

<template>
  <div class="flex flex-col gap-6 pb-12">
    <header class="flex flex-col gap-3 rounded-3xl border border-custom-border bg-surface p-6 shadow-sm">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 class="text-2xl font-bold text-text-primary">Pengaturan KDS</h1>
          <p class="mt-1 max-w-2xl text-sm text-text-secondary">
            Kelola stasiun Layar Dapur (KDS), target routing item, SLA waktu tampil, printer thermal
            terhubung, dan suara notifikasi.
          </p>
        </div>
        <div class="text-right">
          <span
            v-if="outletLabel"
            data-testid="kds-outlet-label"
            class="inline-flex items-center gap-2 rounded-full bg-primary/10 px-3 py-1 text-xs font-bold text-primary"
          >
            {{ outletLabel }}
            <span v-if="isOutletInactive" class="rounded-full bg-error/10 px-2 py-0.5 text-[10px] text-error">
              Nonaktif
            </span>
          </span>
          <span v-else class="text-xs text-text-secondary">Belum ada outlet aktif</span>
          <p class="mt-1 text-[10px] text-text-secondary">
            {{ canEdit ? 'Mode edit: perubahan stasiun dan routing dapat disimpan.' : 'Mode baca saja.' }}
          </p>
        </div>
      </div>

      <p
        v-if="isOutletInactive"
        role="status"
        data-testid="kds-outlet-inactive-banner"
        class="rounded-2xl border border-warning/30 bg-warning/10 p-3 text-xs font-semibold text-warning"
      >
        Outlet {{ outletLabel }} sedang nonaktif. Pengaturan KDS dipaksa baca saja dan perubahan
        ditolak backend dengan 409 outlet_inactive.
      </p>

      <p
        v-if="notice"
        role="status"
        data-testid="kds-settings-notice"
        class="rounded-2xl border border-success/30 bg-success/10 p-3 text-xs font-semibold text-success"
      >
        {{ notice }}
      </p>

      <p
        v-if="store.errorMessage"
        role="alert"
        data-testid="kds-settings-error"
        class="rounded-2xl border border-error/20 bg-error/10 p-3 text-xs text-error"
      >
        {{ store.errorMessage }}
      </p>
    </header>

    <section
      data-testid="kds-stations-section"
      class="space-y-4 rounded-3xl border border-white/60 bg-surface/60 p-5 md:p-6"
      aria-labelledby="kds-stations-title"
    >
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 id="kds-stations-title" class="text-sm font-bold">Stasiun KDS</h2>
          <p class="mt-0.5 text-[11px] text-text-secondary">
            Stasiun Kitchen dan Bar menjadi target tiket produksi. Stasiun Checker hanya untuk Expo
            dan tidak dapat dihubungkan ke printer.
          </p>
        </div>
        <button
          v-if="canEdit"
          type="button"
          data-testid="add-kds-station-btn"
          class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-white shadow-sm hover:opacity-90"
          :disabled="store.isSaving"
          @click="openCreateStation"
        >
          Tambah Stasiun
        </button>
      </div>

      <div v-if="store.isLoading && store.stations.length === 0" class="py-10 text-center text-sm text-text-secondary">
        Memuat stasiun KDS...
      </div>

      <div
        v-else-if="store.stations.length === 0"
        data-testid="kds-stations-empty"
        class="rounded-2xl border border-dashed border-custom-border p-8 text-center text-sm text-text-secondary"
      >
        Belum ada stasiun KDS. Tambahkan stasiun Kitchen atau Bar agar tiket produksi tampil di POS.
      </div>

      <div v-else class="overflow-x-auto">
        <table class="w-full text-left text-xs">
          <thead class="border-b border-custom-border text-text-secondary">
            <tr>
              <th class="py-2 pr-3">Stasiun</th>
              <th class="py-2 pr-3">Role</th>
              <th class="py-2 pr-3">Printer Terhubung</th>
              <th class="py-2 pr-3">SLA (warning / overdue / recall)</th>
              <th class="py-2 pr-3">Suara</th>
              <th class="py-2 pr-3">Default</th>
              <th class="py-2 pr-3">Status</th>
              <th class="py-2 pr-3">Aksi</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="station in store.stations"
              :key="station.id"
              :data-testid="`kds-station-row-${station.id}`"
              class="kds-station-row border-b border-custom-border/60"
            >
              <td class="py-3 pr-3">
                <p class="font-semibold text-text-primary">{{ station.name }}</p>
                <p class="font-mono text-[10px] text-text-secondary">{{ station.code }}</p>
              </td>
              <td class="py-3 pr-3">
                <span class="rounded-full bg-primary/10 px-2 py-0.5 text-[10px] font-semibold uppercase text-primary">
                  {{ ROLE_LABELS[station.role] ?? station.role }}
                </span>
              </td>
              <td class="py-3 pr-3">
                {{ station.linked_printer?.name ?? '—' }}
              </td>
              <td class="py-3 pr-3 tabular-nums text-text-secondary">
                {{ station.warning_minutes }} / {{ station.overdue_minutes }} /
                {{ station.recall_window_minutes }} menit
              </td>
              <td class="py-3 pr-3">{{ station.sound_enabled ? 'Aktif' : 'Mati' }}</td>
              <td class="py-3 pr-3">
                <span v-if="station.is_default_for_role" class="rounded-full bg-success/10 px-2 py-0.5 text-[10px] font-semibold text-success">
                  Ya
                </span>
                <span v-else class="text-text-secondary">—</span>
              </td>
              <td class="py-3 pr-3">
                <span
                  class="rounded-full px-2 py-0.5 text-[10px] font-semibold"
                  :class="station.is_active ? 'bg-success/10 text-success' : 'bg-error/10 text-error'"
                >
                  {{ station.is_active ? 'Aktif' : 'Nonaktif' }}
                </span>
                <span
                  v-if="station.active_tickets_count"
                  class="ml-1 text-[10px] text-text-secondary"
                >
                  {{ station.active_tickets_count }} tiket aktif
                </span>
              </td>
              <td class="py-3 pr-3">
                <div v-if="canEdit" class="flex flex-wrap gap-1.5">
                  <button
                    type="button"
                    data-testid="edit-kds-station-btn"
                    class="rounded-lg border border-custom-border px-2 py-1 text-[10px] font-semibold"
                    :disabled="store.isSaving"
                    @click="openEditStation(station)"
                  >
                    Ubah
                  </button>
                  <button
                    v-if="station.is_active"
                    type="button"
                    data-testid="delete-kds-station-btn"
                    class="rounded-lg border border-error/30 px-2 py-1 text-[10px] font-semibold text-error"
                    :disabled="store.isSaving"
                    @click="deletingStation = station"
                  >
                    Nonaktifkan
                  </button>
                </div>
                <span v-else class="text-[10px] text-text-secondary">Hanya lihat</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <p class="text-[10px] text-text-secondary">
        {{ activeStations.filter((station) => station.role !== 'checker').length }} stasiun produksi
        aktif · {{ store.routes.length }} routing override.
      </p>
    </section>

    <KdsRoutingEditor
      :routes="store.routes"
      :stations="store.stations"
      :categories="categories"
      :products="products"
      :can-edit="canEdit"
      :is-saving="store.isSaving"
      :error-message="store.errorMessage"
      :validation-errors="store.validationErrors"
      @save="saveRoutes"
    />

    <KdsStationFormModal
      :is-open="stationModalOpen"
      :station="editingStation"
      :printers="printers"
      :can-edit="canEdit"
      @close="stationModalOpen = false"
      @saved="onStationSaved"
    />

    <ConfirmModal
      :is-open="deletingStation !== null"
      title="Nonaktifkan Stasiun KDS?"
      :message="`Stasiun ${deletingStation?.name ?? ''} akan dinonaktifkan dan tidak menerima tiket baru.`"
      confirm-text="Nonaktifkan"
      theme="danger"
      :is-loading="store.isSaving"
      @close="deletingStation = null"
      @confirm="confirmDeleteStation"
    />

    <ConfirmModal
      :is-open="detachStation !== null"
      title="Stasiun Masih Dipakai Routing"
      :message="`Stasiun ${detachStation?.name ?? ''} masih menjadi target routing. Nonaktifkan stasiun dan lepaskan semua routing yang mengarah ke stasiun ini?`"
      confirm-text="Nonaktifkan & Lepaskan"
      theme="warning"
      :is-loading="store.isSaving"
      @close="detachStation = null"
      @confirm="confirmDetachAndDelete"
    />
  </div>
</template>
