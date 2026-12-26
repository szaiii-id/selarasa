<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { storeToRefs } from 'pinia';
import { useAuthStore } from '@/shared/stores/authStore';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import MaterialCombobox from '@/features/catalog/modifiers/components/MaterialCombobox.vue';
import { useSupplierStore } from '@/features/purchasing/stores/supplierStore';
import { useUnitStore } from '@/features/inventory/units/stores/unitStore';
import { formatDateID } from '@/features/purchasing/utils/purchasingDisplay';
import type { Supplier, SupplierItemPayload, SupplierPayload } from '@/features/purchasing/types/purchasing';

interface SupplierFormState {
  code: string;
  name: string;
  contact_person: string;
  phone: string;
  email: string;
  address: string;
  npwp: string;
  payment_terms_days: number;
  bank_name: string;
  bank_account_number: string;
  bank_account_holder: string;
  notes: string;
  is_active: boolean;
}

interface SupplierItemRow {
  key: number;
  raw_material_id: number | '';
  supplier_sku: string;
  purchase_unit_id: number | '';
  conversion_factor: string;
  last_unit_price: string;
  min_order_qty: string;
  is_active: boolean;
}

const authStore = useAuthStore();
const outletStore = useActiveOutletStore();
const store = useSupplierStore();
const unitStore = useUnitStore();
const { suppliers, meta, isLoading, isSaving, errorMessage, validationErrors } = storeToRefs(store);
const { activeOutlet } = storeToRefs(outletStore);
const { units } = storeToRefs(unitStore);

const role = computed(() => authStore.user?.role ?? null);
const canManage = computed(() => role.value === 'admin' || role.value === 'manager');
const isInventory = computed(() => role.value === 'inventory');
const validationText = computed(() => Object.values(validationErrors.value).flat().join(' '));

const search = ref('');
const isActiveFilter = ref('');
const page = ref(1);
const notice = ref<string | null>(null);

const makeForm = (): SupplierFormState => ({
  code: '',
  name: '',
  contact_person: '',
  phone: '',
  email: '',
  address: '',
  npwp: '',
  payment_terms_days: 30,
  bank_name: '',
  bank_account_number: '',
  bank_account_holder: '',
  notes: '',
  is_active: true,
});
const form = reactive<SupplierFormState>(makeForm());
const showForm = ref(false);
const editingId = ref<number | null>(null);
const editingVersion = ref<number | null>(null);

const selectedSupplier = ref<Supplier | null>(null);
const showItems = ref(false);
const itemRows = ref<SupplierItemRow[]>([]);
let itemKey = 1;

const load = async (): Promise<void> => {
  await store.fetchList({
    page: page.value,
    per_page: 50,
    ...(search.value.trim() ? { search: search.value.trim() } : {}),
    ...(isActiveFilter.value ? { is_active: isActiveFilter.value === 'true' } : {}),
  });
};

const openCreate = (): void => {
  store.clearErrors();
  notice.value = null;
  editingId.value = null;
  editingVersion.value = null;
  Object.assign(form, makeForm());
  showForm.value = true;
};

const openEdit = (supplier: Supplier): void => {
  store.clearErrors();
  notice.value = null;
  editingId.value = supplier.id;
  editingVersion.value = supplier.version;
  Object.assign(form, {
    code: supplier.code,
    name: supplier.name,
    contact_person: supplier.contact_person ?? '',
    phone: supplier.phone ?? '',
    email: supplier.email ?? '',
    address: supplier.address ?? '',
    npwp: supplier.npwp ?? '',
    payment_terms_days: supplier.payment_terms_days ?? 0,
    bank_name: supplier.bank_name ?? '',
    bank_account_number: supplier.bank_account_number ?? '',
    bank_account_holder: supplier.bank_account_holder ?? '',
    notes: supplier.notes ?? '',
    is_active: supplier.is_active,
  });
  showForm.value = true;
};

const buildPayload = (): SupplierPayload => ({
  code: form.code.trim(),
  name: form.name.trim(),
  contact_person: form.contact_person.trim() || null,
  phone: form.phone.trim() || null,
  email: form.email.trim() || null,
  address: form.address.trim() || null,
  npwp: form.npwp.trim() || null,
  payment_terms_days: Number(form.payment_terms_days) || 0,
  bank_name: form.bank_name.trim() || null,
  bank_account_number: form.bank_account_number.trim() || null,
  bank_account_holder: form.bank_account_holder.trim() || null,
  notes: form.notes.trim() || null,
  is_active: form.is_active,
});

const submitForm = async (): Promise<void> => {
  if (form.code.trim() === '' || form.name.trim() === '') return;
  const payload = buildPayload();
  const saved =
    editingId.value !== null
      ? await store.update(editingId.value, { ...payload, version: editingVersion.value ?? 1 })
      : await store.create(payload);

  if (saved) {
    showForm.value = false;
    notice.value = `Supplier ${saved.code} tersimpan.`;
    await load();
  }
};

const deactivate = async (supplier: Supplier): Promise<void> => {
  const ok = await store.deactivate(supplier.id, supplier.version);
  if (ok) {
    notice.value = `Supplier ${supplier.code} dinonaktifkan.`;
    await load();
  }
};

const openItems = async (supplier: Supplier): Promise<void> => {
  store.clearErrors();
  notice.value = null;
  const ok = await store.fetchDetail(supplier.id);
  if (!ok || !store.current) return;
  if (units.value.length === 0) {
    await unitStore.fetchUnits({ all: 'true' });
  }
  selectedSupplier.value = store.current;
  itemRows.value = (store.current.items ?? []).map((item) => ({
    key: itemKey++,
    raw_material_id: item.raw_material_id,
    supplier_sku: item.supplier_sku ?? '',
    purchase_unit_id: item.purchase_unit_id ?? '',
    conversion_factor: item.conversion_factor,
    last_unit_price: item.last_unit_price,
    min_order_qty: item.min_order_qty ?? '',
    is_active: item.is_active,
  }));
  if (itemRows.value.length === 0) addItemRow();
  showItems.value = true;
  showForm.value = false;
};

const addItemRow = (): void => {
  itemRows.value.push({
    key: itemKey++,
    raw_material_id: '',
    supplier_sku: '',
    purchase_unit_id: '',
    conversion_factor: '1',
    last_unit_price: '0',
    min_order_qty: '',
    is_active: true,
  });
};

const removeItemRow = (key: number): void => {
  itemRows.value = itemRows.value.filter((row) => row.key !== key);
};

const excludedMaterialIds = computed(() =>
  itemRows.value
    .map((row) => row.raw_material_id)
    .filter((id): id is number => typeof id === 'number'),
);

const saveItems = async (): Promise<void> => {
  if (!selectedSupplier.value) return;
  const payload: SupplierItemPayload[] = [];
  for (const row of itemRows.value) {
    if (row.raw_material_id === '') continue;
    payload.push({
      raw_material_id: row.raw_material_id,
      supplier_sku: row.supplier_sku.trim() || null,
      purchase_unit_id: row.purchase_unit_id === '' ? null : row.purchase_unit_id,
      conversion_factor: row.conversion_factor.trim() === '' ? '1' : row.conversion_factor.trim(),
      last_unit_price: row.last_unit_price.trim() === '' ? '0' : row.last_unit_price.trim(),
      min_order_qty: row.min_order_qty.trim() || null,
      is_active: row.is_active,
    });
  }
  const saved = await store.replaceItems(selectedSupplier.value.id, payload);
  if (saved) {
    selectedSupplier.value = saved;
    showItems.value = false;
    notice.value = `Item supplier ${saved.code} disimpan.`;
    await load();
  }
};

const goPage = (next: number): void => {
  if (next < 1 || next > meta.value.last_page) return;
  page.value = next;
  void load();
};

onMounted(() => {
  void load();
});
</script>

<template>
  <div class="flex flex-col gap-5 pb-12">
    <header class="flex flex-wrap items-start justify-between gap-4 rounded-3xl border border-custom-border bg-surface p-6 shadow-sm">
      <div>
        <h1 class="text-2xl font-bold text-text-primary">Supplier</h1>
        <p class="mt-1 text-sm text-text-secondary">
          Master supplier, termin pembayaran, dan daftar bahan yang dipasok.
        </p>
        <p class="mt-1 text-xs text-text-secondary">
          Outlet aktif: {{ activeOutlet ? `${activeOutlet.code} — ${activeOutlet.name}` : '—' }}
          <span v-if="isInventory" class="ml-1 rounded bg-primary/10 px-1.5 py-0.5 font-semibold text-primary">
            Mode ringkas (baca saja)
          </span>
        </p>
      </div>
      <button
        v-if="canManage"
        type="button"
        data-testid="open-supplier-create"
        class="rounded-xl bg-primary px-4 py-2.5 text-sm font-bold text-surface"
        @click="openCreate"
      >
        + Supplier
      </button>
    </header>

    <div
      v-if="errorMessage || validationText"
      role="alert"
      class="rounded-2xl border border-error/30 bg-error/5 p-4 text-xs font-semibold text-error"
    >
      {{ errorMessage }}
      <span v-if="validationText" class="mt-1 block font-normal">{{ validationText }}</span>
    </div>
    <p
      v-if="notice"
      role="status"
      data-testid="supplier-notice"
      class="rounded-2xl border border-success/20 bg-success/5 p-3 text-xs font-semibold text-success"
    >
      {{ notice }}
    </p>

    <section
      v-if="showForm && canManage"
      data-testid="supplier-form-panel"
      class="space-y-4 rounded-2xl border border-custom-border bg-surface p-5"
    >
      <div class="flex items-center justify-between">
        <h2 class="text-sm font-bold">{{ editingId === null ? 'Supplier Baru' : 'Edit Supplier' }}</h2>
        <button type="button" class="text-xs text-text-secondary" @click="showForm = false">Tutup</button>
      </div>
      <div class="grid gap-3 md:grid-cols-3">
        <label class="text-[11px] font-semibold text-text-secondary">
          Kode
          <input
            v-model="form.code"
            data-testid="supplier-code-input"
            aria-label="Kode supplier"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
            placeholder="SUP-001"
          />
        </label>
        <label class="text-[11px] font-semibold text-text-secondary md:col-span-2">
          Nama
          <input
            v-model="form.name"
            data-testid="supplier-name-input"
            aria-label="Nama supplier"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
            placeholder="PT Pemasok Sejahtera"
          />
        </label>
        <label class="text-[11px] font-semibold text-text-secondary">
          Kontak
          <input
            v-model="form.contact_person"
            aria-label="Kontak supplier"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
          />
        </label>
        <label class="text-[11px] font-semibold text-text-secondary">
          Telepon
          <input
            v-model="form.phone"
            aria-label="Telepon supplier"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
          />
        </label>
        <label class="text-[11px] font-semibold text-text-secondary">
          Email
          <input
            v-model="form.email"
            type="email"
            aria-label="Email supplier"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
          />
        </label>
        <label class="text-[11px] font-semibold text-text-secondary">
          Termin (hari)
          <input
            v-model.number="form.payment_terms_days"
            type="number"
            min="0"
            max="180"
            aria-label="Termin pembayaran"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
          />
        </label>
        <label class="text-[11px] font-semibold text-text-secondary">
          NPWP
          <input
            v-model="form.npwp"
            aria-label="NPWP supplier"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
          />
        </label>
        <label class="text-[11px] font-semibold text-text-secondary">
          Bank
          <input
            v-model="form.bank_name"
            aria-label="Nama bank supplier"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
          />
        </label>
        <label class="text-[11px] font-semibold text-text-secondary">
          No. rekening
          <input
            v-model="form.bank_account_number"
            aria-label="Nomor rekening supplier"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
          />
        </label>
        <label class="text-[11px] font-semibold text-text-secondary">
          Atas nama
          <input
            v-model="form.bank_account_holder"
            aria-label="Pemilik rekening supplier"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
          />
        </label>
        <label class="text-[11px] font-semibold text-text-secondary md:col-span-2">
          Alamat
          <input
            v-model="form.address"
            aria-label="Alamat supplier"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
          />
        </label>
        <label class="text-[11px] font-semibold text-text-secondary md:col-span-3">
          Catatan
          <textarea
            v-model="form.notes"
            aria-label="Catatan supplier"
            rows="2"
            class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2 text-sm font-normal"
          />
        </label>
      </div>
      <div class="flex items-center gap-3">
        <label class="flex items-center gap-2 text-xs font-semibold text-text-secondary">
          <input v-model="form.is_active" type="checkbox" aria-label="Supplier aktif" />
          Aktif
        </label>
        <button
          type="button"
          data-testid="supplier-submit"
          class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-50"
          :disabled="isSaving"
          @click="submitForm"
        >
          {{ isSaving ? 'Menyimpan...' : 'Simpan Supplier' }}
        </button>
      </div>
    </section>

    <section
      v-if="showItems && selectedSupplier"
      data-testid="supplier-items-panel"
      class="space-y-4 rounded-2xl border border-custom-border bg-surface p-5"
    >
      <div class="flex items-center justify-between">
        <h2 class="text-sm font-bold">Item Supplier {{ selectedSupplier.code }} — {{ selectedSupplier.name }}</h2>
        <button type="button" class="text-xs text-text-secondary" @click="showItems = false">Tutup</button>
      </div>
      <div
        v-for="(row, index) in itemRows"
        :key="row.key"
        class="grid gap-2 rounded-xl border border-custom-border/70 p-3 md:grid-cols-4"
      >
        <label class="text-[11px] font-semibold text-text-secondary md:col-span-2">
          Bahan {{ index + 1 }}
          <MaterialCombobox
            v-model="row.raw_material_id"
            :combo-label="`Pilih bahan supplier baris ${index + 1}`"
            :excluded-ids="excludedMaterialIds.filter((id) => id !== row.raw_material_id)"
          />
        </label>
        <label class="text-[11px] font-semibold text-text-secondary">
          SKU supplier
          <input
            v-model="row.supplier_sku"
            :aria-label="`SKU supplier baris ${index + 1}`"
            class="mt-1 block w-full rounded-lg border border-white/70 bg-white/70 px-3 py-2 text-sm font-normal"
          />
        </label>
        <label class="text-[11px] font-semibold text-text-secondary">
          Satuan beli
          <select
            v-model="row.purchase_unit_id"
            :aria-label="`Satuan beli baris ${index + 1}`"
            class="mt-1 block w-full rounded-lg border border-white/70 bg-white/70 px-3 py-2 text-sm font-normal"
          >
            <option value="">—</option>
            <option v-for="unit in units" :key="unit.id" :value="unit.id">
              {{ unit.code }} — {{ unit.name }}
            </option>
          </select>
        </label>
        <label class="text-[11px] font-semibold text-text-secondary">
          Faktor konversi
          <input
            v-model="row.conversion_factor"
            :aria-label="`Faktor konversi baris ${index + 1}`"
            class="mt-1 block w-full rounded-lg border border-white/70 bg-white/70 px-3 py-2 text-sm font-normal"
            placeholder="25000"
          />
        </label>
        <label class="text-[11px] font-semibold text-text-secondary">
          Harga terakhir
          <input
            v-model="row.last_unit_price"
            :aria-label="`Harga terakhir baris ${index + 1}`"
            class="mt-1 block w-full rounded-lg border border-white/70 bg-white/70 px-3 py-2 text-sm font-normal"
            placeholder="0"
          />
        </label>
        <label class="text-[11px] font-semibold text-text-secondary">
          Min order
          <input
            v-model="row.min_order_qty"
            :aria-label="`Minimum order baris ${index + 1}`"
            class="mt-1 block w-full rounded-lg border border-white/70 bg-white/70 px-3 py-2 text-sm font-normal"
          />
        </label>
        <div class="flex items-end justify-between gap-2">
          <label class="flex items-center gap-1 text-[11px] font-semibold text-text-secondary">
            <input v-model="row.is_active" type="checkbox" :aria-label="`Item aktif baris ${index + 1}`" />
            Aktif
          </label>
          <button
            type="button"
            class="rounded-lg border border-custom-border px-2 py-1.5 text-xs text-text-secondary"
            :aria-label="`Hapus item baris ${index + 1}`"
            @click="removeItemRow(row.key)"
          >
            ✕
          </button>
        </div>
      </div>
      <div class="flex flex-wrap gap-2">
        <button
          type="button"
          class="rounded-xl border border-dashed border-custom-border px-3 py-1.5 text-xs font-semibold text-text-secondary"
          @click="addItemRow"
        >
          + Tambah Item
        </button>
        <button
          type="button"
          data-testid="supplier-items-submit"
          class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-50"
          :disabled="isSaving"
          @click="saveItems"
        >
          {{ isSaving ? 'Menyimpan...' : 'Simpan Item' }}
        </button>
      </div>
    </section>

    <section class="flex flex-wrap items-end gap-3 rounded-2xl border border-white/60 bg-white/40 p-4">
      <label class="min-w-52 flex-1 text-[11px]">
        <span class="font-semibold text-text-secondary">Cari supplier</span>
        <input
          v-model="search"
          aria-label="Cari supplier"
          class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-1.5"
          placeholder="Kode, nama, atau kontak"
          @keyup.enter="page = 1; load()"
        />
      </label>
      <label class="text-[11px]">
        <span class="font-semibold text-text-secondary">Status</span>
        <select
          v-model="isActiveFilter"
          aria-label="Filter status supplier"
          class="mt-1 block rounded-xl border border-custom-border bg-surface px-3 py-1.5"
        >
          <option value="">Semua</option>
          <option value="true">Aktif</option>
          <option value="false">Nonaktif</option>
        </select>
      </label>
      <button
        type="button"
        class="rounded-xl bg-primary px-4 py-2 text-[11px] font-bold text-surface"
        @click="page = 1; load()"
      >
        Terapkan
      </button>
    </section>

    <p v-if="isLoading" class="py-6 text-center text-xs text-text-secondary">Memuat supplier...</p>

    <section v-else class="overflow-x-auto rounded-2xl border border-white/60 bg-white/40">
      <table class="w-full min-w-[780px] text-left text-xs">
        <thead class="border-b border-custom-border bg-background/60 text-[9px] uppercase text-text-secondary">
          <tr>
            <th class="px-4 py-2">Kode</th>
            <th class="px-4 py-2">Nama</th>
            <th class="px-4 py-2">Kontak</th>
            <th v-if="canManage" class="px-4 py-2">Termin</th>
            <th class="px-4 py-2">Status</th>
            <th class="px-4 py-2">Dibuat</th>
            <th v-if="canManage" class="px-4 py-2 text-right">Aksi</th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="suppliers.length === 0">
            <td :colspan="canManage ? 7 : 5" class="px-4 py-8 text-center text-text-secondary">
              Belum ada supplier.
            </td>
          </tr>
          <tr
            v-for="supplier in suppliers"
            :key="supplier.id"
            :data-testid="`supplier-row-${supplier.id}`"
            class="border-t border-custom-border/50"
          >
            <td class="px-4 py-2.5 font-mono font-bold">{{ supplier.code }}</td>
            <td class="px-4 py-2.5">{{ supplier.name }}</td>
            <td class="px-4 py-2.5 text-text-secondary">
              {{ supplier.contact_person || '—' }} · {{ supplier.phone || '—' }}
            </td>
            <td v-if="canManage" class="px-4 py-2.5">{{ supplier.payment_terms_days ?? 0 }} hari</td>
            <td class="px-4 py-2.5">
              <span
                class="rounded-full px-2 py-0.5 text-[10px] font-bold"
                :class="supplier.is_active ? 'bg-success/10 text-success' : 'bg-text-disabled/10 text-text-secondary'"
              >
                {{ supplier.is_active ? 'Aktif' : 'Nonaktif' }}
              </span>
            </td>
            <td class="px-4 py-2.5">{{ formatDateID(supplier.created_at) }}</td>
            <td v-if="canManage" class="px-4 py-2.5 text-right">
              <div class="inline-flex flex-wrap justify-end gap-1">
                <button
                  type="button"
                  class="rounded-lg border border-custom-border px-2 py-1 text-[10px] font-semibold"
                  @click="openEdit(supplier)"
                >
                  Edit
                </button>
                <button
                  type="button"
                  class="rounded-lg border border-custom-border px-2 py-1 text-[10px] font-semibold"
                  :data-testid="`supplier-items-${supplier.id}`"
                  @click="openItems(supplier)"
                >
                  Item
                </button>
                <button
                  v-if="supplier.is_active"
                  type="button"
                  class="rounded-lg border border-error/30 px-2 py-1 text-[10px] font-semibold text-error"
                  @click="deactivate(supplier)"
                >
                  Nonaktifkan
                </button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </section>

    <div v-if="meta.last_page > 1" class="flex items-center justify-end gap-2 text-xs">
      <button
        type="button"
        class="rounded-lg border border-custom-border px-3 py-1 disabled:opacity-40"
        :disabled="meta.current_page <= 1"
        @click="goPage(meta.current_page - 1)"
      >
        Sebelumnya
      </button>
      <span>{{ meta.current_page }} / {{ meta.last_page }}</span>
      <button
        type="button"
        class="rounded-lg border border-custom-border px-3 py-1 disabled:opacity-40"
        :disabled="meta.current_page >= meta.last_page"
        @click="goPage(meta.current_page + 1)"
      >
        Berikutnya
      </button>
    </div>
  </div>
</template>
