<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAuthStore } from '@/shared/stores/authStore';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import { usePrintingStore } from '@/features/printing/stores/printingStore';
import PrinterFormModal from '@/features/printing/components/PrinterFormModal.vue';
import StationRouteFormModal from '@/features/printing/components/StationRouteFormModal.vue';
import PrintJobDetailModal from '@/features/printing/components/PrintJobDetailModal.vue';
import ConfirmModal from '@shared/components/ConfirmModal.vue';
import { useDateFormat } from '@/shared/composables/useDateFormat';
import type {
  OutletPrinter,
  PrintJob,
  PrintStationRoute,
} from '@shared/types/printing';

const TABS = ['printer', 'routing', 'riwayat'] as const;
type PrintersTab = (typeof TABS)[number];

const TAB_LABELS: Record<PrintersTab, string> = {
  printer: 'Printer',
  routing: 'Routing Stasiun',
  riwayat: 'Riwayat Cetak',
};

const DOC_LABELS: Record<string, string> = {
  receipt: 'Struk',
  kot: 'KOT',
  proforma: 'Bill Sementara',
  void: 'Void',
  shift_report: 'Z-Report',
  open_drawer: 'Buka Laci',
  test_print: 'Test Print',
};

const STATUS_LABELS: Record<string, string> = {
  pending: 'Menunggu',
  printed: 'Tercetak',
  failed: 'Gagal',
};

const route = useRoute();
const router = useRouter();
const authStore = useAuthStore();
const outletStore = useActiveOutletStore();
const store = usePrintingStore();
const { formatDateTime } = useDateFormat();

const normalizeTab = (raw: unknown): PrintersTab => {
  const value = Array.isArray(raw) ? raw[0] : raw;
  return typeof value === 'string' && (TABS as readonly string[]).includes(value)
    ? (value as PrintersTab)
    : 'printer';
};

const activeTab = ref<PrintersTab>(normalizeTab(route.query.tab));
watch(
  () => route.query.tab,
  (raw) => {
    activeTab.value = normalizeTab(raw);
  },
);

const syncQuery = (tab: PrintersTab): void => {
  if (route.query.tab === tab) return;
  void router.replace({ path: route.path, query: { ...route.query, tab } });
};

const activeOutletId = computed(() => outletStore.activeOutletId);
const activeOutlet = computed(() => outletStore.activeOutlet);
const isOutletInactive = computed(
  () => activeOutlet.value !== null && !activeOutlet.value.is_active,
);
const canEdit = computed(
  () => authStore.user?.role === 'admin' && !isOutletInactive.value,
);

const outletLabel = computed(() => {
  const outlet = activeOutlet.value;
  return outlet ? `${outlet.code} — ${outlet.name}` : null;
});

const printerModalOpen = ref(false);
const editingPrinter = ref<OutletPrinter | null>(null);
const routeModalOpen = ref(false);
const editingRoute = ref<PrintStationRoute | null>(null);
const deletingPrinter = ref<OutletPrinter | null>(null);
const deletingRoute = ref<PrintStationRoute | null>(null);
const selectedJob = ref<PrintJob | null>(null);
const notice = ref<string | null>(null);

const jobFilters = ref({
  document_type: '',
  status: '',
  reference_type: '',
  reference_id: '',
  page: 1,
});

const loadActiveTab = async (): Promise<void> => {
  notice.value = null;
  if (activeTab.value === 'printer') {
    await store.loadPrinters();
    return;
  }
  if (activeTab.value === 'routing') {
    await Promise.all([store.loadRoutes(), store.loadPrinters()]);
    return;
  }
  await store.loadJobs(jobParams());
};

const jobParams = (): Record<string, unknown> => {
  const params: Record<string, unknown> = { page: jobFilters.value.page };
  if (jobFilters.value.document_type) params.document_type = jobFilters.value.document_type;
  if (jobFilters.value.status) params.status = jobFilters.value.status;
  if (jobFilters.value.reference_type.trim()) params.reference_type = jobFilters.value.reference_type.trim();
  if (jobFilters.value.reference_id.trim()) params.reference_id = jobFilters.value.reference_id.trim();
  return params;
};

const selectTab = async (tab: PrintersTab): Promise<void> => {
  if (activeTab.value === tab) return;
  activeTab.value = tab;
  syncQuery(tab);
  await loadActiveTab();
};

const applyJobFilters = async (): Promise<void> => {
  jobFilters.value.page = 1;
  await store.loadJobs(jobParams());
};

const changeJobPage = async (page: number): Promise<void> => {
  jobFilters.value.page = page;
  await store.loadJobs(jobParams());
};

const openCreatePrinter = (): void => {
  editingPrinter.value = null;
  printerModalOpen.value = true;
};

const openEditPrinter = (printer: OutletPrinter): void => {
  editingPrinter.value = printer;
  printerModalOpen.value = true;
};

const onPrinterSaved = async (): Promise<void> => {
  printerModalOpen.value = false;
  editingPrinter.value = null;
  notice.value = 'Printer disimpan.';
  await store.loadPrinters();
};

const confirmDeletePrinter = async (): Promise<void> => {
  if (!deletingPrinter.value) return;
  const ok = await store.deletePrinter(deletingPrinter.value);
  if (ok) {
    notice.value = 'Printer dihapus.';
    deletingPrinter.value = null;
    await store.loadPrinters();
  } else {
    deletingPrinter.value = null;
  }
};

const handleTestPrint = async (printer: OutletPrinter): Promise<void> => {
  const job = await store.testPrint(printer.id);
  if (job) {
    selectedJob.value = job;
    notice.value = `Test print job #${job.id} dibuat.`;
  }
};

const openCreateRoute = (): void => {
  editingRoute.value = null;
  routeModalOpen.value = true;
};

const openEditRoute = (stationRoute: PrintStationRoute): void => {
  editingRoute.value = stationRoute;
  routeModalOpen.value = true;
};

const onRouteSaved = async (): Promise<void> => {
  routeModalOpen.value = false;
  editingRoute.value = null;
  notice.value = 'Routing stasiun disimpan.';
  await store.loadRoutes();
};

const confirmDeleteRoute = async (): Promise<void> => {
  if (!deletingRoute.value) return;
  const ok = await store.deleteRoute(deletingRoute.value);
  if (ok) {
    notice.value = 'Routing stasiun dihapus.';
    deletingRoute.value = null;
    await store.loadRoutes();
  } else {
    deletingRoute.value = null;
  }
};

const openJob = async (job: PrintJob): Promise<void> => {
  const detail = await store.loadJob(job.id);
  if (detail) selectedJob.value = detail;
};

const closeJobDetail = async (): Promise<void> => {
  selectedJob.value = null;
  await store.loadJobs(jobParams());
};

const onJobChanged = async (): Promise<void> => {
  selectedJob.value = null;
  await store.loadJobs(jobParams());
};

const docLabel = (type: string): string => DOC_LABELS[type] ?? type;
const statusLabel = (status: string): string => STATUS_LABELS[status] ?? status;
const connectionLabel = (printer: OutletPrinter): string =>
  printer.connection_type === 'network'
    ? `${printer.host ?? '-'}:${printer.port ?? 9100}`
    : printer.usb_path ?? '-';

watch(
  activeOutletId,
  async () => {
    selectedJob.value = null;
    printerModalOpen.value = false;
    routeModalOpen.value = false;
    await loadActiveTab();
  },
);

onMounted(() => {
  syncQuery(activeTab.value);
  void loadActiveTab();
});
</script>

<template>
  <div class="flex flex-col gap-6 pb-12">
    <header class="flex flex-col gap-3 rounded-3xl border border-custom-border bg-surface p-6 shadow-sm">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 class="text-2xl font-bold text-text-primary">Pengaturan Printer</h1>
          <p class="mt-1 max-w-2xl text-sm text-text-secondary">
            Kelola printer thermal per outlet, routing stasiun cetak, dan riwayat antrean cetak.
          </p>
        </div>
        <div class="text-right">
          <span
            v-if="outletLabel"
            data-testid="printers-outlet-label"
            class="inline-flex items-center gap-2 rounded-full bg-primary/10 px-3 py-1 text-xs font-bold text-primary"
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
        data-testid="printers-outlet-inactive-banner"
        class="rounded-2xl border border-warning/30 bg-warning/10 p-3 text-xs font-semibold text-warning"
      >
        Outlet {{ outletLabel }} sedang nonaktif. Pengaturan printer dipaksa baca saja.
      </p>
    </header>

    <nav
      class="flex flex-wrap gap-2 rounded-2xl border border-custom-border bg-surface p-1.5"
      role="tablist"
      aria-label="Tab pengaturan printer"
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
        {{ TAB_LABELS[tab] }}
      </button>
    </nav>

    <p
      v-if="notice"
      role="status"
      data-testid="printers-notice"
      class="rounded-2xl border border-success/30 bg-success/10 p-3 text-xs font-semibold text-success"
    >
      {{ notice }}
    </p>

    <p
      v-if="store.errorMessage"
      role="alert"
      data-testid="printers-error"
      class="rounded-2xl border border-error/30 bg-error/10 p-3 text-xs font-semibold text-error"
    >
      {{ store.errorMessage }}
    </p>

    <section v-if="activeTab === 'printer'" class="rounded-3xl border border-custom-border bg-surface p-5">
      <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 class="text-sm font-bold text-text-primary">Daftar Printer</h2>
          <p class="text-xs text-text-secondary">{{ store.printers.length }} printer terdaftar di outlet ini.</p>
        </div>
        <button
          v-if="canEdit"
          type="button"
          data-testid="add-printer-btn"
          class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-white"
          @click="openCreatePrinter"
        >
          Tambah Printer
        </button>
      </div>

      <div v-if="store.isLoading" class="py-10 text-center text-sm text-text-secondary">Memuat printer...</div>
      <div v-else-if="store.printers.length === 0" data-testid="printers-empty" class="py-10 text-center text-sm text-text-secondary">
        Belum ada printer. Tambahkan printer untuk mulai mencetak.
      </div>
      <div v-else class="overflow-x-auto">
        <table class="w-full text-left text-xs">
          <thead class="border-b border-custom-border text-text-secondary">
            <tr>
              <th class="py-2 pr-3">Nama</th>
              <th class="py-2 pr-3">Koneksi</th>
              <th class="py-2 pr-3">Kolom</th>
              <th class="py-2 pr-3">Laci Kas</th>
              <th class="py-2 pr-3">Status</th>
              <th class="py-2 pr-3">Aksi</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="printer in store.printers"
              :key="printer.id"
              :data-testid="`printer-row-${printer.id}`"
              class="border-b border-custom-border/60"
            >
              <td class="py-3 pr-3">
                <span class="font-semibold text-text-primary">{{ printer.name }}</span>
                <span class="ml-1 text-[10px] text-text-secondary">v{{ printer.version }}</span>
              </td>
              <td class="py-3 pr-3">
                <span class="rounded-full bg-primary/10 px-2 py-0.5 text-[10px] font-semibold uppercase text-primary">
                  {{ printer.connection_type }}
                </span>
                <span class="ml-1 text-text-secondary">{{ connectionLabel(printer) }}</span>
              </td>
              <td class="py-3 pr-3 tabular-nums">{{ printer.chars_per_line }}</td>
              <td class="py-3 pr-3">{{ printer.supports_cash_drawer ? 'Ya' : 'Tidak' }}</td>
              <td class="py-3 pr-3">
                <span
                  class="rounded-full px-2 py-0.5 text-[10px] font-semibold"
                  :class="printer.is_active ? 'bg-success/10 text-success' : 'bg-error/10 text-error'"
                >
                  {{ printer.is_active ? 'Aktif' : 'Nonaktif' }}
                </span>
              </td>
              <td class="py-3 pr-3">
                <div class="flex flex-wrap gap-1.5">
                  <button
                    v-if="canEdit"
                    type="button"
                    data-testid="test-print-btn"
                    class="rounded-lg border border-custom-border px-2 py-1 text-[10px] font-semibold"
                    :disabled="store.isSaving"
                    @click="handleTestPrint(printer)"
                  >
                    Test Print
                  </button>
                  <button
                    v-if="canEdit"
                    type="button"
                    data-testid="edit-printer-btn"
                    class="rounded-lg border border-custom-border px-2 py-1 text-[10px] font-semibold"
                    @click="openEditPrinter(printer)"
                  >
                    Ubah
                  </button>
                  <button
                    v-if="canEdit"
                    type="button"
                    data-testid="delete-printer-btn"
                    class="rounded-lg border border-error/30 px-2 py-1 text-[10px] font-semibold text-error"
                    @click="deletingPrinter = printer"
                  >
                    Hapus
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <section v-else-if="activeTab === 'routing'" class="rounded-3xl border border-custom-border bg-surface p-5">
      <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 class="text-sm font-bold text-text-primary">Routing Stasiun</h2>
          <p class="text-xs text-text-secondary">
            Tentukan printer untuk tiap jenis dokumen. KOT dapat dipecah per kategori produk.
          </p>
        </div>
        <button
          v-if="canEdit"
          type="button"
          data-testid="add-route-btn"
          class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-white"
          @click="openCreateRoute"
        >
          Tambah Routing
        </button>
      </div>

      <div v-if="store.isLoading" class="py-10 text-center text-sm text-text-secondary">Memuat routing...</div>
      <div v-else-if="store.routes.length === 0" data-testid="routes-empty" class="py-10 text-center text-sm text-text-secondary">
        Belum ada routing stasiun.
      </div>
      <div v-else class="overflow-x-auto">
        <table class="w-full text-left text-xs">
          <thead class="border-b border-custom-border text-text-secondary">
            <tr>
              <th class="py-2 pr-3">Stasiun</th>
              <th class="py-2 pr-3">Dokumen</th>
              <th class="py-2 pr-3">Kategori</th>
              <th class="py-2 pr-3">Printer</th>
              <th class="py-2 pr-3">Status</th>
              <th class="py-2 pr-3">Aksi</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="item in store.routes"
              :key="item.id"
              :data-testid="`route-row-${item.id}`"
              class="border-b border-custom-border/60"
            >
              <td class="py-3 pr-3">
                <p class="font-semibold text-text-primary">{{ item.name }}</p>
                <p class="text-[10px] text-text-secondary">{{ item.station_key }}</p>
              </td>
              <td class="py-3 pr-3">{{ docLabel(item.document_type) }}</td>
              <td class="py-3 pr-3">{{ item.product_category?.name ?? '—' }}</td>
              <td class="py-3 pr-3">
                {{ item.printer?.name ?? `#${item.printer_id}` }}
                <span v-if="item.printer && !item.printer.is_active" class="ml-1 text-error">(nonaktif)</span>
              </td>
              <td class="py-3 pr-3">
                <span
                  class="rounded-full px-2 py-0.5 text-[10px] font-semibold"
                  :class="item.is_active ? 'bg-success/10 text-success' : 'bg-error/10 text-error'"
                >
                  {{ item.is_active ? 'Aktif' : 'Nonaktif' }}
                </span>
              </td>
              <td class="py-3 pr-3">
                <div v-if="canEdit" class="flex flex-wrap gap-1.5">
                  <button
                    type="button"
                    data-testid="edit-route-btn"
                    class="rounded-lg border border-custom-border px-2 py-1 text-[10px] font-semibold"
                    @click="openEditRoute(item)"
                  >
                    Ubah
                  </button>
                  <button
                    type="button"
                    data-testid="delete-route-btn"
                    class="rounded-lg border border-error/30 px-2 py-1 text-[10px] font-semibold text-error"
                    @click="deletingRoute = item"
                  >
                    Hapus
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <section v-else class="rounded-3xl border border-custom-border bg-surface p-5">
      <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
        <div>
          <h2 class="text-sm font-bold text-text-primary">Riwayat Cetak</h2>
          <p class="text-xs text-text-secondary">
            {{ store.jobMeta.total }} print job di outlet ini.
          </p>
        </div>
        <form class="flex flex-wrap items-end gap-2" @submit.prevent="applyJobFilters">
          <label class="text-[10px] font-semibold text-text-secondary">
            Dokumen
            <select
              v-model="jobFilters.document_type"
              data-testid="job-filter-document-type"
              class="mt-1 block rounded-lg border border-custom-border bg-surface px-2 py-1.5 text-xs"
            >
              <option value="">Semua</option>
              <option v-for="(label, value) in DOC_LABELS" :key="value" :value="value">{{ label }}</option>
            </select>
          </label>
          <label class="text-[10px] font-semibold text-text-secondary">
            Status
            <select
              v-model="jobFilters.status"
              data-testid="job-filter-status"
              class="mt-1 block rounded-lg border border-custom-border bg-surface px-2 py-1.5 text-xs"
            >
              <option value="">Semua</option>
              <option value="pending">Menunggu</option>
              <option value="printed">Tercetak</option>
              <option value="failed">Gagal</option>
            </select>
          </label>
          <label class="text-[10px] font-semibold text-text-secondary">
            Ref ID
            <input
              v-model="jobFilters.reference_id"
              data-testid="job-filter-ref-id"
              class="mt-1 block w-20 rounded-lg border border-custom-border bg-surface px-2 py-1.5 text-xs"
            />
          </label>
          <button
            type="submit"
            data-testid="job-filter-submit"
            class="rounded-lg bg-primary px-3 py-2 text-xs font-bold text-white"
          >
            Filter
          </button>
        </form>
      </div>

      <div v-if="store.isLoading" class="py-10 text-center text-sm text-text-secondary">Memuat riwayat cetak...</div>
      <div v-else-if="store.jobs.length === 0" data-testid="jobs-empty" class="py-10 text-center text-sm text-text-secondary">
        Belum ada print job.
      </div>
      <div v-else class="space-y-3">
        <div class="overflow-x-auto">
          <table class="w-full text-left text-xs">
            <thead class="border-b border-custom-border text-text-secondary">
              <tr>
                <th class="py-2 pr-3">Job</th>
                <th class="py-2 pr-3">Dokumen</th>
                <th class="py-2 pr-3">Printer / Stasiun</th>
                <th class="py-2 pr-3">Referensi</th>
                <th class="py-2 pr-3">Status</th>
                <th class="py-2 pr-3">Waktu</th>
                <th class="py-2 pr-3">Aksi</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="job in store.jobs"
                :key="job.id"
                :data-testid="`job-row-${job.id}`"
                class="border-b border-custom-border/60"
              >
                <td class="py-3 pr-3 font-semibold">#{{ job.id }}<span v-if="job.is_reprint" class="ml-1 text-[10px] text-warning">reprint #{{ job.copy_number }}</span></td>
                <td class="py-3 pr-3">{{ docLabel(job.document_type) }}</td>
                <td class="py-3 pr-3">{{ job.printer_name ?? '—' }}<span class="block text-[10px] text-text-secondary">{{ job.station_name ?? job.station_key }}</span></td>
                <td class="py-3 pr-3">{{ job.reference_number ?? job.reference_id ?? '—' }}</td>
                <td class="py-3 pr-3">
                  <span
                    class="rounded-full px-2 py-0.5 text-[10px] font-semibold"
                    :class="{
                      'bg-success/10 text-success': job.status === 'printed',
                      'bg-error/10 text-error': job.status === 'failed',
                      'bg-warning/10 text-warning': job.status === 'pending',
                    }"
                  >
                    {{ statusLabel(job.status) }}
                  </span>
                </td>
                <td class="py-3 pr-3">{{ formatDateTime(job.created_at) }}</td>
                <td class="py-3 pr-3">
                  <button
                    type="button"
                    data-testid="open-job-btn"
                    class="rounded-lg border border-custom-border px-2 py-1 text-[10px] font-semibold"
                    @click="openJob(job)"
                  >
                    Detail & Preview
                  </button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <div class="flex items-center justify-between text-xs text-text-secondary">
          <span>Halaman {{ store.jobMeta.current_page }} dari {{ store.jobMeta.last_page }}</span>
          <div class="flex gap-2">
            <button
              type="button"
              class="rounded-lg border border-custom-border px-3 py-1.5 font-semibold disabled:opacity-40"
              :disabled="store.jobMeta.current_page <= 1"
              @click="changeJobPage(store.jobMeta.current_page - 1)"
            >
              Sebelumnya
            </button>
            <button
              type="button"
              class="rounded-lg border border-custom-border px-3 py-1.5 font-semibold disabled:opacity-40"
              :disabled="store.jobMeta.current_page >= store.jobMeta.last_page"
              @click="changeJobPage(store.jobMeta.current_page + 1)"
            >
              Berikutnya
            </button>
          </div>
        </div>
      </div>
    </section>

    <PrinterFormModal
      :is-open="printerModalOpen"
      :printer="editingPrinter"
      :can-edit="canEdit"
      @close="printerModalOpen = false"
      @saved="onPrinterSaved"
    />
    <StationRouteFormModal
      :is-open="routeModalOpen"
      :route="editingRoute"
      :printers="store.printers"
      :can-edit="canEdit"
      @close="routeModalOpen = false"
      @saved="onRouteSaved"
    />
    <PrintJobDetailModal
      v-if="selectedJob"
      :job="selectedJob"
      :can-edit="canEdit"
      @close="closeJobDetail"
      @changed="onJobChanged"
    />

    <ConfirmModal
      :is-open="deletingPrinter !== null"
      title="Hapus Printer?"
      :message="`Printer ${deletingPrinter?.name ?? ''} akan dihapus dari outlet ini.`"
      confirm-text="Hapus"
      theme="danger"
      :is-loading="store.isSaving"
      @close="deletingPrinter = null"
      @confirm="confirmDeletePrinter"
    />
    <ConfirmModal
      :is-open="deletingRoute !== null"
      title="Hapus Routing Stasiun?"
      :message="`Routing ${deletingRoute?.name ?? ''} akan dihapus.`"
      confirm-text="Hapus"
      theme="danger"
      :is-loading="store.isSaving"
      @close="deletingRoute = null"
      @confirm="confirmDeleteRoute"
    />
  </div>
</template>
