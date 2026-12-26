<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import type {
  KdsStation,
  KdsStationRoute,
  KdsStationRoutePayload,
} from '@shared/types/kds';

interface CategoryOption {
  id: number;
  name: string;
}

interface ProductOption {
  id: number;
  name: string;
  sku?: string;
}

interface DraftRoute {
  key: number;
  scope_type: 'category' | 'product';
  category_id: number | null;
  product_id: number | null;
  station_id: number | null;
}

const props = defineProps<{
  routes: KdsStationRoute[];
  stations: KdsStation[];
  categories: CategoryOption[];
  products: ProductOption[];
  canEdit: boolean;
  isSaving: boolean;
  errorMessage: string | null;
  validationErrors: Record<string, string[]>;
}>();

const emit = defineEmits<{
  (e: 'save', routes: KdsStationRoutePayload[]): void;
}>();

let nextKey = 1;

const draft = ref<DraftRoute[]>([]);

const productionStations = computed(() =>
  props.stations.filter(
    (station) =>
      station.is_active && (station.role === 'kitchen' || station.role === 'bar'),
  ),
);

const seedDraft = (): void => {
  draft.value = props.routes.map((route) => ({
    key: nextKey++,
    scope_type: route.scope_type,
    category_id: route.category_id,
    product_id: route.product_id,
    station_id: route.station_id,
  }));
};

watch(
  () => props.routes,
  () => {
    seedDraft();
  },
  { immediate: true },
);

const validationMessages = computed(() =>
  Object.values(props.validationErrors).flat(),
);

const addRow = (): void => {
  draft.value.push({
    key: nextKey++,
    scope_type: 'category',
    category_id: null,
    product_id: null,
    station_id: productionStations.value[0]?.id ?? null,
  });
};

const removeRow = (key: number): void => {
  draft.value = draft.value.filter((row) => row.key !== key);
};

const changeScope = (row: DraftRoute): void => {
  row.category_id = null;
  row.product_id = null;
};

const changeTarget = (row: DraftRoute, event: Event): void => {
  const value = Number((event.target as HTMLSelectElement).value);
  if (row.scope_type === 'category') {
    row.category_id = Number.isNaN(value) ? null : value;
    row.product_id = null;
  } else {
    row.product_id = Number.isNaN(value) ? null : value;
    row.category_id = null;
  }
};

const targetValue = (row: DraftRoute): number | null =>
  row.scope_type === 'category' ? row.category_id : row.product_id;

const save = (): void => {
  if (!props.canEdit || props.isSaving) return;

  const payload: KdsStationRoutePayload[] = [];
  for (const row of draft.value) {
    if (row.station_id === null) continue;
    if (row.scope_type === 'category' && row.category_id !== null) {
      payload.push({
        scope_type: 'category',
        category_id: row.category_id,
        station_id: row.station_id,
      });
    }
    if (row.scope_type === 'product' && row.product_id !== null) {
      payload.push({
        scope_type: 'product',
        product_id: row.product_id,
        station_id: row.station_id,
      });
    }
  }
  emit('save', payload);
};
</script>

<template>
  <section
    data-testid="kds-routing-editor"
    class="space-y-4 rounded-3xl border border-white/60 bg-surface/60 p-5 md:p-6"
    aria-labelledby="kds-routing-title"
  >
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h2 id="kds-routing-title" class="text-sm font-bold">Routing Override</h2>
        <p class="mt-0.5 max-w-2xl text-[11px] text-text-secondary">
          Aturan eksplisit per produk atau kategori. Urutan resolusi: override produk, override
          kategori, warisan printer KOT stasiun terhubung, lalu stasiun Kitchen default.
        </p>
      </div>
      <button
        v-if="canEdit"
        type="button"
        data-testid="kds-add-route-btn"
        class="rounded-xl border border-custom-border px-3 py-1.5 text-xs font-bold hover:bg-white/60"
        :disabled="isSaving"
        @click="addRow"
      >
        Tambah Route
      </button>
    </div>

    <p
      v-if="errorMessage"
      role="alert"
      data-testid="kds-routing-error"
      class="rounded-xl border border-error/20 bg-error/10 p-3 text-xs text-error"
    >
      {{ errorMessage }}
    </p>

    <ul
      v-if="validationMessages.length > 0"
      data-testid="kds-routing-validation"
      class="list-inside list-disc rounded-xl border border-error/20 bg-error/5 p-3 text-xs text-error"
    >
      <li v-for="(message, index) in validationMessages" :key="`${index}-${message}`">
        {{ message }}
      </li>
    </ul>

    <div v-if="draft.length === 0" data-testid="kds-routes-empty" class="text-xs text-text-secondary">
      Belum ada override routing. Tanpa override, tiket mengikuti printer KOT atau stasiun Kitchen
      default.
    </div>

    <div v-else class="space-y-3">
      <div
        v-for="row in draft"
        :key="row.key"
        data-testid="kds-route-row"
        class="grid gap-3 rounded-2xl border border-custom-border bg-white/40 p-3 sm:grid-cols-12"
      >
        <label class="block sm:col-span-2">
          <span class="mb-1 block text-[10px] font-bold uppercase tracking-wider text-text-secondary">
            Scope
          </span>
          <select
            v-model="row.scope_type"
            data-testid="kds-route-scope-select"
            class="w-full rounded-xl border border-custom-border bg-surface px-2 py-2 text-xs"
            :disabled="!canEdit || isSaving"
            @change="changeScope(row)"
          >
            <option value="category">Kategori</option>
            <option value="product">Produk</option>
          </select>
        </label>

        <label class="block sm:col-span-5">
          <span class="mb-1 block text-[10px] font-bold uppercase tracking-wider text-text-secondary">
            Target
          </span>
          <select
            :value="targetValue(row) ?? ''"
            data-testid="kds-route-target-select"
            class="w-full rounded-xl border border-custom-border bg-surface px-2 py-2 text-xs"
            :disabled="!canEdit || isSaving"
            @change="changeTarget(row, $event)"
          >
            <option value="">Pilih {{ row.scope_type === 'category' ? 'kategori' : 'produk' }}</option>
            <template v-if="row.scope_type === 'category'">
              <option v-for="category in categories" :key="category.id" :value="category.id">
                {{ category.name }}
              </option>
            </template>
            <template v-else>
              <option v-for="product in products" :key="product.id" :value="product.id">
                {{ product.name }}{{ product.sku ? ` · ${product.sku}` : '' }}
              </option>
            </template>
          </select>
        </label>

        <label class="block sm:col-span-4">
          <span class="mb-1 block text-[10px] font-bold uppercase tracking-wider text-text-secondary">
            Stasiun Tujuan
          </span>
          <select
            v-model="row.station_id"
            data-testid="kds-route-station-select"
            class="w-full rounded-xl border border-custom-border bg-surface px-2 py-2 text-xs"
            :disabled="!canEdit || isSaving"
          >
            <option :value="null">Pilih stasiun</option>
            <option v-for="station in productionStations" :key="station.id" :value="station.id">
              {{ station.name }} ({{ station.code }})
            </option>
          </select>
        </label>

        <div v-if="canEdit" class="flex items-end sm:col-span-1">
          <button
            type="button"
            data-testid="kds-route-remove-btn"
            aria-label="Hapus route"
            class="w-full rounded-xl border border-error/30 px-2 py-2 text-xs font-bold text-error hover:bg-error/10"
            :disabled="isSaving"
            @click="removeRow(row.key)"
          >
            ×
          </button>
        </div>
      </div>
    </div>

    <div v-if="canEdit" class="flex flex-wrap items-center gap-3">
      <button
        type="button"
        data-testid="kds-save-routes-btn"
        class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-40"
        :disabled="isSaving"
        @click="save"
      >
        {{ isSaving ? 'Menyimpan...' : 'Simpan Routing' }}
      </button>
      <span v-if="productionStations.length === 0" class="text-[11px] text-warning">
        Belum ada stasiun Kitchen/Bar aktif untuk tujuan routing.
      </span>
    </div>
  </section>
</template>
