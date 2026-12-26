<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { storeToRefs } from 'pinia';
import { useModifierStore } from '../stores/modifierStore';
import type { ProductModifierAttachmentPayload } from '../types/modifier';

defineProps<{ canWrite: boolean }>();

const store = useModifierStore();
const { products, allGroups, isLoading, validationErrors, errorMessage } =
  storeToRefs(store);

const selectedProductId = ref<number | ''>('');
const rows = ref<
  { modifier_group_id: number; min_select_override: string; max_select_override: string; sort_order: number }[]
>([]);
const groupToAdd = ref<number | ''>('');
const successMessage = ref<string | null>(null);
const isLoadingAttachments = ref(false);
let attachmentRequestId = 0;

const selectedProduct = computed(() =>
  products.value.find((product) => product.id === selectedProductId.value),
);

const groupById = computed(
  () => new Map(allGroups.value.map((group) => [group.id, group])),
);

const availableGroups = computed(() => {
  const used = new Set(rows.value.map((row) => row.modifier_group_id));
  return allGroups.value.filter((group) => !used.has(group.id));
});

const rowGroup = (row: { modifier_group_id: number }) => groupById.value.get(row.modifier_group_id);

const effectiveMin = (row: { modifier_group_id: number; min_select_override: string }) => {
  const group = rowGroup(row);
  if (!group) return null;
  return row.min_select_override === '' ? group.min_select : Number(row.min_select_override);
};

const effectiveMax = (row: { modifier_group_id: number; max_select_override: string }) => {
  const group = rowGroup(row);
  if (!group) return null;
  return row.max_select_override === '' ? group.max_select : Number(row.max_select_override);
};

const rowWarning = (row: { modifier_group_id: number; min_select_override: string; max_select_override: string }) => {
  const group = rowGroup(row);
  if (!group) return null;

  const min = effectiveMin(row);
  const max = effectiveMax(row);

  if (min !== null && max !== null && min > max) {
    return 'Effective minimum exceeds the effective maximum.';
  }

  if (min !== null && min > (group.options_count ?? 0)) {
    return 'Effective minimum exceeds the active option count.';
  }

  if (group.selection_type === 'single' && (max ?? 0) > 1) {
    return 'A single-select group allows at most one option.';
  }

  return null;
};

type AttachmentRow = {
  modifier_group_id: number;
  min_select_override: string;
  max_select_override: string;
  sort_order: number;
};

const toRows = (
  attachments: { modifier_group_id: number; min_select_override: number | null; max_select_override: number | null; sort_order: number }[],
): AttachmentRow[] =>
  attachments.map((attachment) => ({
    modifier_group_id: attachment.modifier_group_id,
    min_select_override:
      attachment.min_select_override === null ? '' : String(attachment.min_select_override),
    max_select_override:
      attachment.max_select_override === null ? '' : String(attachment.max_select_override),
    sort_order: attachment.sort_order,
  }));

const loadAttachments = async () => {
  const requestId = ++attachmentRequestId;
  successMessage.value = null;
  rows.value = [];

  if (selectedProductId.value === '') {
    isLoadingAttachments.value = false;
    return;
  }

  isLoadingAttachments.value = true;

  try {
    const attachments = await store.fetchProductAttachments(Number(selectedProductId.value));

    if (requestId !== attachmentRequestId) return;

    rows.value = toRows(attachments);
  } finally {
    if (requestId === attachmentRequestId) {
      isLoadingAttachments.value = false;
    }
  }
};

const addRow = () => {
  if (groupToAdd.value === '') return;

  rows.value.push({
    modifier_group_id: Number(groupToAdd.value),
    min_select_override: '',
    max_select_override: '',
    sort_order: rows.value.length,
  });
  groupToAdd.value = '';
};

const removeRow = (index: number) => {
  rows.value.splice(index, 1);
};

const save = async () => {
  if (selectedProductId.value === '') return;

  const payload: ProductModifierAttachmentPayload[] = rows.value.map((row, index) => ({
    modifier_group_id: row.modifier_group_id,
    min_select_override: row.min_select_override === '' ? null : Number(row.min_select_override),
    max_select_override: row.max_select_override === '' ? null : Number(row.max_select_override),
    sort_order: Number(row.sort_order ?? index),
  }));

  const success = await store.saveProductAttachments(Number(selectedProductId.value), payload);

  if (success) {
    successMessage.value = 'Attachments saved.';
    rows.value = toRows(store.productAttachments);
  }
};

watch(selectedProductId, loadAttachments);

onMounted(() => {
  store.fetchProducts();
  store.fetchAllGroups();
});
</script>

<template>
  <div class="bg-surface/40 backdrop-blur-xl border border-white/60 rounded-3xl shadow-sm p-5 space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div>
        <h2 class="text-base font-bold">Product panel</h2>
        <p class="text-xs text-text-secondary mt-0.5">
          Attach modifier groups to a product and override their selection limits.
        </p>
      </div>
      <button
        v-if="canWrite"
        type="button"
        :disabled="isLoading || isLoadingAttachments || selectedProductId === ''"
        class="px-4 py-2 rounded-xl bg-primary text-white text-xs font-bold disabled:opacity-40"
        @click="save"
      >
        Save attachments
      </button>
    </div>

    <div>
      <label for="modifier-product" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
        Product
      </label>
      <select
        id="modifier-product"
        v-model="selectedProductId"
        class="w-full max-w-md px-4 py-2.5 rounded-xl bg-white/60 border border-white/70 text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
      >
        <option value="">Select a product...</option>
        <option v-for="product in products" :key="product.id" :value="product.id">
          {{ product.name }} ({{ product.sku }}) - {{ product.stock_mode }}
        </option>
      </select>
    </div>

    <p
      v-if="selectedProduct?.stock_mode === 'none'"
      class="text-[11px] text-warning"
    >
      This product does not track stock: attaching a group that has recipe rules will be rejected.
    </p>

    <div
      v-if="errorMessage"
      role="alert"
      class="p-3 rounded-xl bg-error/10 border border-error/20 text-xs text-error"
    >
      {{ errorMessage }}
    </div>

    <div
      v-if="successMessage"
      role="status"
      class="p-3 rounded-xl bg-success/10 border border-success/20 text-xs text-success"
    >
      {{ successMessage }}
    </div>

    <p v-if="selectedProductId === ''" class="text-sm text-text-secondary py-6 text-center">
      Select a product to see its attached modifier groups.
    </p>

    <p
      v-else-if="isLoadingAttachments"
      role="status"
      class="text-sm text-text-secondary py-6 text-center"
    >
      Loading modifier groups...
    </p>

    <template v-else>
      <ul v-if="rows.length > 0" class="space-y-3">
        <li
          v-for="(row, index) in rows"
          :key="row.modifier_group_id"
          class="p-4 rounded-2xl bg-white/50 border border-white/70 space-y-3"
        >
          <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
              <p class="text-sm font-semibold">{{ rowGroup(row)?.name ?? `Group #${row.modifier_group_id}` }}</p>
              <p class="text-[10px] text-text-secondary">
                {{ rowGroup(row)?.selection_type ?? '-' }} &middot;
                {{ rowGroup(row)?.options_count ?? 0 }} active options &middot;
                effective {{ effectiveMin(row) }} / {{ effectiveMax(row) }}
              </p>
            </div>
            <button
              v-if="canWrite"
              type="button"
              class="px-3 py-1.5 rounded-lg border border-error/30 text-xs font-semibold text-error hover:bg-error/5"
              @click="removeRow(index)"
            >
              Remove
            </button>
          </div>

          <div class="grid gap-3 sm:grid-cols-3">
            <label class="text-[10px] font-bold uppercase tracking-widest text-text-secondary">
              Min override
              <input
                v-model="row.min_select_override"
                type="number"
                min="0"
                step="1"
                :disabled="!canWrite"
                class="mt-1 w-full px-3 py-2 rounded-lg bg-white/70 border border-white/70 text-sm font-normal outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
              />
            </label>
            <label class="text-[10px] font-bold uppercase tracking-widest text-text-secondary">
              Max override
              <input
                v-model="row.max_select_override"
                type="number"
                min="0"
                step="1"
                :disabled="!canWrite"
                class="mt-1 w-full px-3 py-2 rounded-lg bg-white/70 border border-white/70 text-sm font-normal outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
              />
            </label>
            <label class="text-[10px] font-bold uppercase tracking-widest text-text-secondary">
              Sort order
              <input
                v-model.number="row.sort_order"
                type="number"
                min="0"
                step="1"
                :disabled="!canWrite"
                class="mt-1 w-full px-3 py-2 rounded-lg bg-white/70 border border-white/70 text-sm font-normal outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
              />
            </label>
          </div>

          <p v-if="rowWarning(row)" class="text-[11px] text-warning">{{ rowWarning(row) }}</p>
        </li>
      </ul>

      <p v-else class="text-sm text-text-secondary py-4 text-center">
        No modifier groups attached to this product yet.
      </p>

      <div v-if="canWrite" class="flex flex-wrap items-end gap-3 pt-2 border-t border-white/60">
        <label class="flex-1 min-w-[200px] text-[10px] font-bold uppercase tracking-widest text-text-secondary">
          Add group
          <select
            v-model="groupToAdd"
            class="mt-1 w-full px-4 py-2.5 rounded-xl bg-white/60 border border-white/70 text-sm font-normal outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
          >
            <option value="">Select a group...</option>
            <option v-for="group in availableGroups" :key="group.id" :value="group.id">
              {{ group.name }}
            </option>
          </select>
        </label>
        <button
          type="button"
          :disabled="groupToAdd === ''"
          class="px-4 py-2.5 rounded-xl border border-custom-border text-xs font-semibold hover:bg-white/60 disabled:opacity-40"
          @click="addRow"
        >
          Add
        </button>
      </div>

      <p v-if="validationErrors.groups" class="text-[11px] text-error">
        {{ validationErrors.groups[0] }}
      </p>
    </template>
  </div>
</template>
