<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { usePrintingStore } from '../stores/printingStore';
import { catalogCategoryApi } from '@/features/catalog/categories/api/catalogCategoryApi';
import type { ProductCategory } from '@/features/catalog/categories/types/productCategory';
import type {
  OutletPrinter,
  PrintDocumentType,
  PrintStationRoute,
  PrintStationRoutePayload,
} from '@shared/types/printing';

const props = defineProps<{
  isOpen: boolean;
  route: PrintStationRoute | null;
  printers: OutletPrinter[];
  canEdit: boolean;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'saved'): void;
}>();

const store = usePrintingStore();
const categories = ref<ProductCategory[]>([]);

const form = reactive({
  station_key: '',
  name: '',
  document_type: 'receipt' as PrintDocumentType,
  product_category_id: '' as string | number,
  printer_id: '' as string | number,
  is_active: true,
});

const title = computed(() => (props.route ? 'Ubah Routing Stasiun' : 'Tambah Routing Stasiun'));
const firstError = (field: string): string => store.validationErrors[field]?.[0] ?? '';

const loadCategories = async (): Promise<void> => {
  try {
    const response = await catalogCategoryApi.getCategories({ all: 'true' });
    categories.value = (response.data.data ?? []) as ProductCategory[];
  } catch {
    categories.value = [];
  }
};

onMounted(() => {
  void loadCategories();
});

watch(
  () => [props.isOpen, props.route] as const,
  ([isOpen, route]) => {
    if (!isOpen) return;
    store.resetFeedback();
    form.station_key = route?.station_key ?? '';
    form.name = route?.name ?? '';
    form.document_type = (route?.document_type as PrintDocumentType) ?? 'receipt';
    form.product_category_id = route?.product_category_id ?? '';
    form.printer_id = route?.printer_id ?? '';
    form.is_active = route?.is_active ?? true;
    void loadCategories();
  },
  { immediate: true },
);

const close = (): void => {
  if (store.isSaving) return;
  emit('close');
};

const submit = async (): Promise<void> => {
  if (!props.canEdit || store.isSaving) return;

  const payload: PrintStationRoutePayload = {
    station_key: form.station_key.trim(),
    name: form.name.trim(),
    document_type: form.document_type,
    product_category_id:
      form.document_type === 'kot' && form.product_category_id !== ''
        ? Number(form.product_category_id)
        : null,
    printer_id: Number(form.printer_id),
    is_active: form.is_active,
  };

  const ok = props.route
    ? await store.updateRoute(props.route.id, {
        ...payload,
        expected_version: props.route.version,
      })
    : await store.createRoute(payload);

  if (ok) emit('saved');
};
</script>

<template>
  <Teleport to="body">
    <div
      v-if="isOpen"
      class="fixed inset-0 z-50 flex items-center justify-center bg-background/80 p-4 backdrop-blur-sm"
      @click.self="close"
    >
      <form
        data-testid="route-form-modal"
        class="max-h-full w-full max-w-lg overflow-y-auto rounded-3xl border border-custom-border bg-surface p-6 shadow-2xl"
        @submit.prevent="submit"
      >
        <div class="mb-4 flex items-center justify-between gap-3">
          <h2 class="text-lg font-bold text-text-primary">{{ title }}</h2>
          <button type="button" class="text-sm text-text-secondary" @click="close">Tutup</button>
        </div>

        <p
          v-if="store.errorMessage"
          role="alert"
          data-testid="route-form-error"
          class="mb-4 rounded-xl border border-error/30 bg-error/10 p-3 text-xs text-error"
        >
          {{ store.errorMessage }}
        </p>

        <div class="space-y-4 text-sm">
          <div class="grid gap-4 sm:grid-cols-2">
            <label class="block">
              <span class="mb-1 block text-xs font-semibold text-text-secondary">Station Key</span>
              <input
                v-model="form.station_key"
                data-testid="route-station-key-input"
                maxlength="32"
                placeholder="kitchen_hot"
                class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2"
                :disabled="!canEdit || store.isSaving"
              />
              <p v-if="firstError('station_key')" class="mt-1 text-xs text-error">{{ firstError('station_key') }}</p>
            </label>
            <label class="block">
              <span class="mb-1 block text-xs font-semibold text-text-secondary">Nama Stasiun</span>
              <input
                v-model="form.name"
                data-testid="route-name-input"
                maxlength="64"
                placeholder="Dapur Panas"
                class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2"
                :disabled="!canEdit || store.isSaving"
              />
              <p v-if="firstError('name')" class="mt-1 text-xs text-error">{{ firstError('name') }}</p>
            </label>
          </div>

          <div class="grid gap-4 sm:grid-cols-2">
            <label class="block">
              <span class="mb-1 block text-xs font-semibold text-text-secondary">Jenis Dokumen</span>
              <select
                v-model="form.document_type"
                data-testid="route-document-type-select"
                class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2"
                :disabled="!canEdit || store.isSaving"
              >
                <option value="receipt">Struk Pembayaran</option>
                <option value="kot">KOT (Dapur)</option>
                <option value="proforma">Bill Sementara</option>
                <option value="void">Void</option>
                <option value="shift_report">Laporan Shift (Z-Report)</option>
              </select>
              <p v-if="firstError('document_type')" class="mt-1 text-xs text-error">{{ firstError('document_type') }}</p>
            </label>

            <label class="block">
              <span class="mb-1 block text-xs font-semibold text-text-secondary">Printer</span>
              <select
                v-model="form.printer_id"
                data-testid="route-printer-select"
                class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2"
                :disabled="!canEdit || store.isSaving"
              >
                <option value="" disabled>Pilih printer</option>
                <option v-for="printer in printers" :key="printer.id" :value="printer.id">
                  {{ printer.name }}
                </option>
              </select>
              <p v-if="firstError('printer_id')" class="mt-1 text-xs text-error">{{ firstError('printer_id') }}</p>
            </label>
          </div>

          <label v-if="form.document_type === 'kot'" class="block">
            <span class="mb-1 block text-xs font-semibold text-text-secondary">
              Kategori Produk <span class="font-normal text-text-secondary">(opsional, kosong = semua)</span>
            </span>
            <select
              v-model="form.product_category_id"
              data-testid="route-category-select"
              class="w-full rounded-xl border border-custom-border bg-surface px-3 py-2"
              :disabled="!canEdit || store.isSaving"
            >
              <option value="">Semua kategori</option>
              <option v-for="category in categories" :key="category.id" :value="category.id">
                {{ category.name }}
              </option>
            </select>
            <p v-if="firstError('product_category_id')" class="mt-1 text-xs text-error">
              {{ firstError('product_category_id') }}
            </p>
          </label>

          <label class="flex items-center gap-2 text-xs font-semibold">
            <input
              v-model="form.is_active"
              data-testid="route-active-checkbox"
              type="checkbox"
              :disabled="!canEdit || store.isSaving"
            />
            Aktif
          </label>
        </div>

        <div class="mt-6 flex justify-end gap-2">
          <button
            type="button"
            class="rounded-xl border border-custom-border px-4 py-2 text-sm font-semibold"
            :disabled="store.isSaving"
            @click="close"
          >
            Batal
          </button>
          <button
            type="submit"
            data-testid="route-submit"
            class="rounded-xl bg-primary px-4 py-2 text-sm font-bold text-white disabled:opacity-50"
            :disabled="!canEdit || store.isSaving"
          >
            {{ store.isSaving ? 'Menyimpan...' : 'Simpan' }}
          </button>
        </div>
      </form>
    </div>
  </Teleport>
</template>
