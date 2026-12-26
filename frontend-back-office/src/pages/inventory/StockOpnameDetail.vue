<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { storeToRefs } from 'pinia';
import { useAuthStore } from '@/shared/stores/authStore';
import { useStockOpnameStore } from '@/features/inventory/opnames/stores/stockOpnameStore';
import { newIdempotencyKey } from '@shared/utils/idempotencyKey';
import {
  buildOpnameItemPayloads,
  filterOpnameItems,
  isBlindHidden,
  materialLabel,
  type EditableOpnameItem,
  type OpnameQuickFilter,
} from '@/features/inventory/opnames/utils/opnameDisplay';
import { OPNAME_REASON_CODES } from '@/features/inventory/opnames/types/stockOpname';

const route = useRoute();
const authStore = useAuthStore();
const store = useStockOpnameStore();
const { current, units, isLoading, isSaving, errorMessage, errorCode, validationErrors } =
  storeToRefs(store);

const opnameId = computed(() => Number(route.params.id));
const role = computed(() => authStore.user?.role ?? null);
const canApprove = computed(() => role.value === 'admin' || role.value === 'manager');
const canEdit = computed(() => current.value?.status === 'in_progress');
const blindHidden = computed(() => (current.value ? isBlindHidden(current.value, role.value) : false));
const quickFilter = ref<OpnameQuickFilter>('all');
const editable = ref<EditableOpnameItem[]>([]);
const actionReason = ref('');
const showActionForm = ref<'reject' | 'cancel' | null>(null);

const statusLabel = computed(() => current.value?.status ?? '');
const filteredItems = computed(() => {
  const items = current.value?.items ?? [];
  const ids = new Set(filterOpnameItems(items, quickFilter.value, blindHidden.value).map((item) => item.id));
  return items.filter((item) => ids.has(item.id));
});
const editableById = (id: number): EditableOpnameItem | undefined =>
  editable.value.find((row) => row.id === id);

const buildEditable = (): void => {
  editable.value = (current.value?.items ?? []).map((item) => ({
    id: item.id,
    counted_qty: item.counted_qty ?? '',
    input_unit_id: item.input_unit_id ?? '',
    input_qty: item.input_qty ?? '',
    reason_code: item.reason_code ?? '',
    notes: item.notes ?? '',
  }));
};

watch(() => current.value?.id, buildEditable);

const load = async (): Promise<void> => {
  await Promise.all([store.fetchDetail(opnameId.value), store.loadLookups()]);
  buildEditable();
};

const clearInput = (row: EditableOpnameItem): void => {
  row.input_unit_id = '';
  row.input_qty = '';
};

const clearCounted = (row: EditableOpnameItem): void => {
  row.counted_qty = '';
};

const saveDraft = async (): Promise<void> => {
  if (!current.value) return;

  const saved = await store.saveItems(
    opnameId.value,
    current.value.version,
    buildOpnameItemPayloads(editable.value),
  );
  if (saved) buildEditable();
};

const refreshSnapshot = async (): Promise<void> => {
  if (!current.value) return;
  const saved = await store.refreshSnapshot(opnameId.value, current.value.version);
  if (saved) buildEditable();
};

const startSession = async (): Promise<void> => {
  if (!current.value) return;
  const started = await store.start(opnameId.value, current.value.version);
  if (started) buildEditable();
};

const submitSession = async (): Promise<void> => {
  if (!current.value) return;
  await store.submit(opnameId.value, current.value.version);
};

const submitAction = async (): Promise<void> => {
  if (!current.value || !showActionForm.value) return;
  const reason = actionReason.value.trim();
  if (reason.length < 3) return;

  if (showActionForm.value === 'reject') {
    const updated = await store.reject(opnameId.value, current.value.version, reason);
    if (updated) {
      actionReason.value = '';
      showActionForm.value = null;
    }
    return;
  }

  const updated = await store.cancel(opnameId.value, current.value.version, reason);
  if (updated) {
    actionReason.value = '';
    showActionForm.value = null;
  }
};

const approveSession = async (): Promise<void> => {
  if (!current.value) return;
  await store.approve(opnameId.value, current.value.version, newIdempotencyKey());
};

const formatQty = (value: string | null | undefined): string => (value === null || value === undefined ? '—' : value);

const validationText = computed(() => Object.values(validationErrors.value).flat().join(' '));

watch(opnameId, () => {
  void load();
});

onMounted(() => {
  void load();
});
</script>

<template>
  <div class="flex flex-col gap-5 pb-12">
    <header class="flex flex-wrap items-start justify-between gap-4 rounded-3xl border border-custom-border bg-surface p-6 shadow-sm">
      <div>
        <router-link to="/inventory/opnames" class="text-xs font-semibold text-primary hover:underline">
          ← Kembali ke daftar
        </router-link>
        <h1 class="mt-1 text-2xl font-bold">{{ current?.opname_number ?? 'Stock Opname' }}</h1>
        <p class="mt-1 text-xs text-text-secondary">
          Status <strong>{{ statusLabel }}</strong> · versi {{ current?.version ?? '—' }} ·
          cakupan {{ current?.scope_type ?? '—' }}
          <span v-if="current?.is_blind_count" class="ml-1 rounded-full bg-info/10 px-2 py-0.5 text-[9px] font-bold text-info">
            blind count
          </span>
        </p>
      </div>
      <div class="flex flex-wrap gap-2">
        <button
          v-if="current?.status === 'draft'"
          type="button"
          class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-50"
          :disabled="isSaving"
          @click="startSession"
        >
          Mulai Hitung
        </button>
        <button
          v-if="canEdit"
          type="button"
          class="rounded-xl border border-custom-border px-4 py-2 text-xs font-bold disabled:opacity-50"
          :disabled="isSaving"
          @click="refreshSnapshot"
        >
          Refresh Snapshot
        </button>
        <button
          v-if="canEdit"
          type="button"
          class="rounded-xl border border-custom-border px-4 py-2 text-xs font-bold disabled:opacity-50"
          :disabled="isSaving"
          @click="saveDraft"
        >
          Simpan Draft
        </button>
        <button
          v-if="canEdit"
          type="button"
          class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-50"
          :disabled="isSaving"
          @click="submitSession"
        >
          Submit
        </button>
        <button
          v-if="canApprove && current?.status === 'submitted'"
          type="button"
          class="rounded-xl bg-success px-4 py-2 text-xs font-bold text-white disabled:opacity-50"
          :disabled="isSaving"
          @click="approveSession"
        >
          Approve &amp; Post
        </button>
        <button
          v-if="canApprove && current?.status === 'submitted'"
          type="button"
          class="rounded-xl border border-warning/40 px-4 py-2 text-xs font-bold text-warning"
          @click="showActionForm = showActionForm === 'reject' ? null : 'reject'"
        >
          Reject
        </button>
        <button
          v-if="canApprove && ['draft', 'in_progress', 'submitted'].includes(current?.status ?? '')"
          type="button"
          class="rounded-xl border border-error/40 px-4 py-2 text-xs font-bold text-error"
          @click="showActionForm = showActionForm === 'cancel' ? null : 'cancel'"
        >
          Batalkan
        </button>
      </div>
    </header>

    <p v-if="blindHidden" data-testid="blind-count-banner" class="rounded-2xl border border-info/20 bg-info/5 p-3 text-xs text-info">
      Blind count aktif: angka sistem, variance, dan angka concurrent disembunyikan selama
      penghitungan.
    </p>

    <div
      v-if="errorMessage"
      role="alert"
      class="rounded-2xl border border-error/30 bg-error/5 p-4 text-xs font-semibold text-error"
    >
      <span v-if="errorCode" class="mr-1 rounded bg-error/10 px-1.5 py-0.5 font-mono text-[10px]">{{ errorCode }}</span>
      {{ errorMessage }}
      <span v-if="validationText" class="mt-1 block font-normal">{{ validationText }}</span>
    </div>

    <section
      v-if="showActionForm"
      class="flex flex-wrap items-end gap-3 rounded-2xl border border-custom-border bg-surface p-4"
    >
      <label class="min-w-64 flex-1 text-xs font-semibold text-text-secondary">
        {{ showActionForm === 'reject' ? 'Alasan penolakan' : 'Alasan pembatalan' }}
        <textarea
          v-model="actionReason"
          rows="2"
          aria-label="Alasan aksi opname"
          class="mt-1 block w-full rounded-xl border border-custom-border bg-surface px-3 py-2"
        />
      </label>
      <button
        type="button"
        class="rounded-xl bg-primary px-4 py-2 text-xs font-bold text-surface disabled:opacity-50"
        :disabled="isSaving || actionReason.trim().length < 3"
        @click="submitAction"
      >
        Konfirmasi
      </button>
    </section>

    <p v-if="isLoading" class="py-6 text-center text-xs text-text-secondary">Memuat sesi opname...</p>

    <template v-else-if="current">
      <section class="flex flex-wrap items-center gap-2">
        <button
          v-for="filter in ([
            ['all', 'Semua'],
            ['uncounted', 'Belum Dihitung'],
            ['counted', 'Sudah Dihitung'],
            ['recount', 'Perlu Recount'],
            ['variance', 'Ada Selisih'],
          ] as [OpnameQuickFilter, string][])"
          :key="filter[0]"
          type="button"
          class="rounded-xl border px-3 py-1.5 text-[11px] font-bold"
          :class="quickFilter === filter[0] ? 'border-primary bg-primary text-surface' : 'border-custom-border bg-surface'"
          @click="quickFilter = filter[0]"
        >
          {{ filter[1] }}
        </button>
      </section>

      <section class="overflow-x-auto rounded-2xl border border-white/60 bg-white/40">
        <table class="w-full min-w-[1050px] text-left text-[11px]">
          <thead class="border-b border-custom-border bg-background/60 text-[9px] uppercase text-text-secondary">
            <tr>
              <th class="px-3 py-2">Bahan</th>
              <th v-if="!blindHidden" class="px-3 py-2 text-right">Sistem</th>
              <th class="px-3 py-2">Hasil Hitung</th>
              <th class="px-3 py-2">Konversi</th>
              <th v-if="!blindHidden" class="px-3 py-2 text-right">Variansi</th>
              <th v-if="canApprove" class="px-3 py-2 text-right">Nilai</th>
              <th class="px-3 py-2">Alasan</th>
              <th class="px-3 py-2">Catatan</th>
              <th class="px-3 py-2">Status</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="item in filteredItems"
              :key="item.id"
              :data-testid="`opname-item-${item.raw_material_id}`"
              class="border-b border-custom-border/40 last:border-0"
            >
              <td class="px-3 py-2">
                <p class="font-semibold">{{ materialLabel(item) }}</p>
                <span
                  v-if="item.raw_material && !item.raw_material.is_active"
                  class="mr-1 rounded bg-text-disabled/10 px-1.5 text-[9px] font-bold text-text-secondary"
                >
                  Nonaktif
                </span>
                <span
                  v-if="item.raw_material?.is_deleted"
                  class="rounded bg-error/10 px-1.5 text-[9px] font-bold text-error"
                >
                  Terhapus
                </span>
                <span
                  v-if="item.has_concurrent_movements"
                  class="ml-1 rounded bg-warning/10 px-1.5 text-[9px] font-bold text-warning"
                >
                  Ada mutasi paralel
                  <template v-if="!blindHidden && item.concurrent_movements_qty">
                    ({{ item.concurrent_movements_qty }})
                  </template>
                </span>
              </td>
              <td v-if="!blindHidden" class="px-3 py-2 text-right tabular-nums">
                {{ formatQty(item.system_qty_snapshot) }}
              </td>
              <td class="px-3 py-2">
                <input
                  v-if="canEdit && editableById(item.id)"
                  :value="editableById(item.id)?.counted_qty"
                  type="text"
                  inputmode="decimal"
                  :aria-label="`Hasil hitung ${item.raw_material?.sku ?? item.raw_material_id}`"
                  class="w-24 rounded-lg border border-custom-border bg-surface px-2 py-1"
                  @input="(event) => { const row = editableById(item.id); if (row) { row.counted_qty = (event.target as HTMLInputElement).value; clearInput(row); } }"
                />
                <span v-else>{{ formatQty(item.counted_qty) }}</span>
              </td>
              <td class="px-3 py-2">
                <div v-if="canEdit && editableById(item.id)" class="flex gap-1">
                  <input
                    :value="editableById(item.id)?.input_qty"
                    type="text"
                    inputmode="decimal"
                    :aria-label="`Jumlah konversi ${item.raw_material?.sku ?? item.raw_material_id}`"
                    class="w-20 rounded-lg border border-custom-border bg-surface px-2 py-1"
                    @input="(event) => { const row = editableById(item.id); if (row) { row.input_qty = (event.target as HTMLInputElement).value; clearCounted(row); } }"
                  />
                  <select
                    :value="editableById(item.id)?.input_unit_id"
                    :aria-label="`Satuan konversi ${item.raw_material?.sku ?? item.raw_material_id}`"
                    class="rounded-lg border border-custom-border bg-surface px-1 py-1"
                    @change="(event) => { const row = editableById(item.id); if (row) { row.input_unit_id = Number((event.target as HTMLSelectElement).value) || ''; clearCounted(row); } }"
                  >
                    <option value="">Satuan</option>
                    <option v-for="unit in units" :key="unit.id" :value="unit.id">{{ unit.code }}</option>
                  </select>
                </div>
                <span v-else>{{ item.input_qty ? `${item.input_qty} ${units.find((u) => u.id === item.input_unit_id)?.code ?? ''}` : '—' }}</span>
              </td>
              <td v-if="!blindHidden" class="px-3 py-2 text-right font-bold tabular-nums">
                {{ formatQty(item.variance_qty) }}
              </td>
              <td v-if="canApprove" class="px-3 py-2 text-right tabular-nums">
                {{ item.variance_value ?? '—' }}
              </td>
              <td class="px-3 py-2">
                <select
                  v-if="canEdit && editableById(item.id)"
                  :value="editableById(item.id)?.reason_code"
                  :aria-label="`Alasan ${item.raw_material?.sku ?? item.raw_material_id}`"
                  class="rounded-lg border border-custom-border bg-surface px-1 py-1"
                  @change="(event) => { const row = editableById(item.id); if (row) row.reason_code = (event.target as HTMLSelectElement).value; }"
                >
                  <option value="">—</option>
                  <option v-for="code in OPNAME_REASON_CODES" :key="code" :value="code">{{ code }}</option>
                </select>
                <span v-else>{{ item.reason_code ?? '—' }}</span>
              </td>
              <td class="px-3 py-2">
                <input
                  v-if="canEdit && editableById(item.id)"
                  :value="editableById(item.id)?.notes"
                  :aria-label="`Catatan ${item.raw_material?.sku ?? item.raw_material_id}`"
                  class="w-32 rounded-lg border border-custom-border bg-surface px-2 py-1"
                  @input="(event) => { const row = editableById(item.id); if (row) row.notes = (event.target as HTMLInputElement).value; }"
                />
                <span v-else>{{ item.notes ?? '—' }}</span>
              </td>
              <td class="px-3 py-2">
                <span v-if="item.is_recount_flagged" class="rounded bg-warning/10 px-2 py-0.5 text-[9px] font-bold text-warning">
                  Perlu recount
                </span>
                <span v-else-if="item.stock_movement_id" class="rounded bg-success/10 px-2 py-0.5 text-[9px] font-bold text-success">
                  Posted
                </span>
                <span v-else class="text-text-secondary">—</span>
              </td>
            </tr>
          </tbody>
        </table>
      </section>

      <section class="rounded-2xl border border-white/60 bg-white/40 p-4">
        <h2 class="mb-2 text-sm font-bold">Riwayat Aktivitas</h2>
        <ul class="space-y-1 text-[11px]">
          <li v-for="event in current.events" :key="event.id" class="flex flex-wrap gap-2">
            <span class="font-mono font-semibold">{{ event.event_type }}</span>
            <span class="text-text-secondary">{{ event.actor?.name ?? event.actor_id }}</span>
            <span class="text-text-secondary">{{ event.created_at }}</span>
          </li>
        </ul>
      </section>
    </template>
  </div>
</template>
