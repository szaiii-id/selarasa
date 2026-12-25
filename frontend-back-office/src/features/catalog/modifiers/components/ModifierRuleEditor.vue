<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import { useModalFocus } from '@shared/composables/useModalFocus';
import type {
  ModifierLookupMaterial,
  ModifierLookupUnit,
  ModifierOption,
  ModifierRuleAction,
  ModifierRulePayload,
  ModifierRulesResponse,
} from '../types/modifier';

const props = withDefaults(
  defineProps<{
    isOpen: boolean;
    isLoading: boolean;
    option: ModifierOption | null;
    rulesResponse: ModifierRulesResponse | null;
    materials: ModifierLookupMaterial[];
    units: ModifierLookupUnit[];
    errors: Record<string, string[]>;
    generalError: string | null;
    readonly?: boolean;
    isLoadingLookups?: boolean;
    lookupError?: string | null;
  }>(),
  {
    readonly: false,
    isLoadingLookups: false,
    lookupError: null,
  },
);

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'save', payload: { expectedVersion: number; rules: ModifierRulePayload[] }): void;
  (e: 'retry-lookups'): void;
}>();

const titleId = useId();
const dialogPanel = ref<HTMLElement | null>(null);
const QTY_PATTERN = /^\d{1,14}(\.\d{1,4})?$/;
const MAX_RULES = 20;

useModalFocus(dialogPanel, () => props.isOpen, {
  canClose: () => !props.isLoading,
  onClose: () => emit('close'),
});

interface DraftRule {
  action: ModifierRuleAction;
  target_raw_material_id: number | '';
  replacement_raw_material_id: number | '';
  qty: string;
  unit_id: number | '';
}

const emptyRule = (): DraftRule => ({
  action: 'REMOVE',
  target_raw_material_id: '',
  replacement_raw_material_id: '',
  qty: '',
  unit_id: '',
});

const rows = ref<DraftRule[]>([]);

const rowsFromResponse = (response: ModifierRulesResponse | null): DraftRule[] =>
  (response?.rules ?? []).map((rule) => ({
    action: rule.action,
    target_raw_material_id: rule.target_raw_material_id,
    replacement_raw_material_id: rule.replacement_raw_material_id ?? '',
    qty: rule.qty ?? '',
    unit_id: rule.unit_id ?? '',
  }));

// The parent opens the dialog before the rules request finishes, so the rows
// must sync both on open and when the response arrives — otherwise reopening
// an option with saved rules shows an empty builder.
watch(
  () => [props.isOpen, props.rulesResponse] as const,
  ([isOpen, response]) => {
    if (!isOpen) return;

    rows.value = rowsFromResponse(response);
  },
  { immediate: true },
);

const duplicateTargets = computed(() => {
  const counts = new Map<number, number>();

  for (const row of rows.value) {
    if (row.target_raw_material_id === '') continue;
    counts.set(row.target_raw_material_id, (counts.get(row.target_raw_material_id) ?? 0) + 1);
  }

  return new Set([...counts.entries()].filter(([, count]) => count > 1).map(([id]) => id));
});

const qtyIsValid = (qty: string): boolean =>
  QTY_PATTERN.test(qty) && Number(qty) > 0;

const isRowValid = (row: DraftRule): boolean => {
  if (row.target_raw_material_id === '') return false;

  switch (row.action) {
    case 'REMOVE':
      return row.replacement_raw_material_id === '' && row.qty === '' && row.unit_id === '';
    case 'SCALE':
      return qtyIsValid(row.qty) && row.unit_id === '' && row.replacement_raw_material_id === '';
    case 'REPLACE':
      return (
        row.replacement_raw_material_id !== '' &&
        row.replacement_raw_material_id !== row.target_raw_material_id &&
        ((row.qty === '' && row.unit_id === '') || (row.qty !== '' && row.unit_id !== '' && qtyIsValid(row.qty)))
      );
    case 'ADD':
      return qtyIsValid(row.qty) && row.unit_id !== '';
  }

  return false;
};

const canSave = computed(
  () =>
    rows.value.length <= MAX_RULES &&
    rows.value.every(isRowValid) &&
    duplicateTargets.value.size === 0,
);

const canAddRule = computed(
  () => rows.value.length < MAX_RULES && !props.isLoadingLookups && !props.lookupError,
);

const lookupsDisabled = computed(() => Boolean(props.isLoadingLookups || props.lookupError));

const onActionChange = (row: DraftRule): void => {
  if (row.action === 'REMOVE') {
    row.replacement_raw_material_id = '';
    row.qty = '';
    row.unit_id = '';
  }

  if (row.action === 'SCALE') {
    row.replacement_raw_material_id = '';
    row.unit_id = '';
  }

  if (row.action === 'ADD') {
    row.replacement_raw_material_id = '';
  }
};

const addRule = (): void => {
  if (rows.value.length >= MAX_RULES) return;
  rows.value.push(emptyRule());
};

const removeRule = (index: number): void => {
  rows.value.splice(index, 1);
};

const rowError = (index: number, field: string): string | undefined =>
  props.errors[`rules.${index}.${field}`]?.[0];

const impactHint = (action: ModifierRuleAction): string => {
  switch (action) {
    case 'REMOVE':
      return 'Removes the target material from the base recipe.';
    case 'SCALE':
      return 'Multiplies the remaining target quantity by the factor.';
    case 'REPLACE':
      return 'Replaces the target; an empty quantity inherits the target quantity.';
    case 'ADD':
      return 'Adds material on top of the recipe, independently of REPLACE.';
  }
};

const save = (): void => {
  if (!canSave.value || props.isLoading) return;

  const rules: ModifierRulePayload[] = rows.value.map((row) => ({
    action: row.action,
    target_raw_material_id:
      row.target_raw_material_id === '' ? null : Number(row.target_raw_material_id),
    replacement_raw_material_id:
      row.action === 'REPLACE' && row.replacement_raw_material_id !== ''
        ? Number(row.replacement_raw_material_id)
        : null,
    qty: row.action === 'REMOVE' || row.qty === '' ? null : row.qty,
    unit_id:
      ['ADD', 'REPLACE'].includes(row.action) && row.unit_id !== '' ? Number(row.unit_id) : null,
  }));

  emit('save', {
    expectedVersion: props.rulesResponse?.version ?? props.option?.version ?? 0,
    rules,
  });
};

const handleClose = () => {
  if (props.isLoading) return;
  emit('close');
};
</script>

<template>
  <Teleport to="body">
    <Transition
      enter-active-class="transition duration-200"
      enter-from-class="opacity-0"
      enter-to-class="opacity-100"
      leave-active-class="transition duration-150"
      leave-from-class="opacity-100"
      leave-to-class="opacity-0"
    >
      <div
        v-if="isOpen"
        class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/40 backdrop-blur-sm"
        @click.self="handleClose"
      >
        <div
          ref="dialogPanel"
          role="dialog"
          aria-modal="true"
          :aria-labelledby="titleId"
          tabindex="-1"
          class="w-full max-w-3xl bg-surface rounded-3xl shadow-2xl overflow-hidden outline-none max-h-[92vh] flex flex-col"
        >
          <div class="px-6 py-5 border-b border-white/60 flex items-center justify-between shrink-0">
            <div>
              <h2 :id="titleId" class="text-lg font-bold">Recipe Rules</h2>
              <p class="text-xs text-text-secondary mt-0.5">
                {{ option?.name }} &middot; version {{ rulesResponse?.version ?? option?.version ?? 0 }}
                &middot; {{ rows.length }}/20 rules
              </p>
            </div>
            <button
              type="button"
              aria-label="Close dialog"
              class="w-8 h-8 rounded-lg hover:bg-black/5 text-text-secondary flex items-center justify-center focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
              @click="handleClose"
            >
              <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
              </svg>
            </button>
          </div>

          <div class="px-6 py-5 overflow-y-auto overscroll-contain space-y-4">
            <div
              v-if="generalError"
              role="alert"
              class="p-3 rounded-xl bg-error/10 border border-error/20 text-xs text-error"
            >
              {{ generalError }}
            </div>

            <div
              v-if="errors.rules"
              role="alert"
              class="p-3 rounded-xl bg-error/10 border border-error/20 text-xs text-error"
            >
              {{ errors.rules[0] }}
            </div>

            <div
              v-if="isLoadingLookups"
              role="status"
              class="p-3 rounded-xl bg-info/10 border border-info/20 text-xs text-info"
            >
              Loading materials and units...
            </div>

            <div
              v-else-if="lookupError"
              role="alert"
              class="p-3 rounded-xl bg-error/10 border border-error/20 text-xs text-error flex flex-wrap items-center justify-between gap-3"
            >
              <span>{{ lookupError }}</span>
              <button
                type="button"
                class="px-3 py-1.5 rounded-lg border border-error/30 font-semibold hover:bg-error/10"
                @click="emit('retry-lookups')"
              >
                Retry
              </button>
            </div>

            <p v-if="rows.length === 0" class="text-sm text-text-secondary py-6 text-center">
              No rules yet. This option only changes the price delta.
            </p>

            <fieldset
              v-for="(row, index) in rows"
              :key="index"
              class="p-4 rounded-2xl bg-white/50 border border-white/70 space-y-3"
            >
              <legend class="sr-only">Rule {{ index + 1 }}</legend>

              <div class="flex items-center justify-between gap-2">
                <span class="text-[10px] font-bold uppercase tracking-widest text-text-secondary">
                  Rule {{ index + 1 }}
                </span>
                <button
                  v-if="!readonly"
                  type="button"
                  class="px-3 py-1.5 rounded-lg border border-error/30 text-xs font-semibold text-error hover:bg-error/5"
                  @click="removeRule(index)"
                >
                  Remove
                </button>
              </div>

              <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <label class="text-[10px] font-bold uppercase tracking-widest text-text-secondary">
                  Action
                  <select
                    v-model="row.action"
                    aria-label="Rule action"
                    :disabled="readonly"
                    class="mt-1 w-full px-3 py-2 rounded-lg bg-white/70 border border-white/70 text-sm font-normal outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                    @change="onActionChange(row)"
                  >
                    <option value="REMOVE">REMOVE</option>
                    <option value="SCALE">SCALE</option>
                    <option value="REPLACE">REPLACE</option>
                    <option value="ADD">ADD</option>
                  </select>
                </label>

                <label class="text-[10px] font-bold uppercase tracking-widest text-text-secondary">
                  Target material
                  <select
                    v-model="row.target_raw_material_id"
                    aria-label="Target material"
                    :disabled="readonly || lookupsDisabled"
                    class="mt-1 w-full px-3 py-2 rounded-lg bg-white/70 border text-sm font-normal outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                    :class="
                      rowError(index, 'target_raw_material_id') || duplicateTargets.has(Number(row.target_raw_material_id))
                        ? 'border-error'
                        : 'border-white/70'
                    "
                  >
                    <option value="">Select...</option>
                    <option v-for="material in materials" :key="material.id" :value="material.id">
                      {{ material.name }} ({{ material.sku }})
                    </option>
                  </select>
                  <span v-if="rowError(index, 'target_raw_material_id')" class="mt-1 block text-[10px] text-error normal-case tracking-normal">
                    {{ rowError(index, 'target_raw_material_id') }}
                  </span>
                  <span
                    v-else-if="duplicateTargets.has(Number(row.target_raw_material_id))"
                    class="mt-1 block text-[10px] text-error normal-case tracking-normal"
                  >
                    Each material may appear only once per option.
                  </span>
                </label>

                <label
                  v-if="row.action === 'REPLACE'"
                  class="text-[10px] font-bold uppercase tracking-widest text-text-secondary"
                >
                  Replacement material
                  <select
                    v-model="row.replacement_raw_material_id"
                    aria-label="Replacement material"
                    :disabled="readonly || lookupsDisabled"
                    class="mt-1 w-full px-3 py-2 rounded-lg bg-white/70 border text-sm font-normal outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                    :class="rowError(index, 'replacement_raw_material_id') ? 'border-error' : 'border-white/70'"
                  >
                    <option value="">Select...</option>
                    <option
                      v-for="material in materials"
                      :key="material.id"
                      :value="material.id"
                      :disabled="material.id === row.target_raw_material_id"
                    >
                      {{ material.name }} ({{ material.sku }})
                    </option>
                  </select>
                  <span v-if="rowError(index, 'replacement_raw_material_id')" class="mt-1 block text-[10px] text-error normal-case tracking-normal">
                    {{ rowError(index, 'replacement_raw_material_id') }}
                  </span>
                </label>

                <label
                  v-if="row.action !== 'REMOVE'"
                  class="text-[10px] font-bold uppercase tracking-widest text-text-secondary"
                >
                  {{ row.action === 'SCALE' ? 'Factor' : 'Quantity' }}
                  <input
                    v-model="row.qty"
                    type="text"
                    inputmode="decimal"
                    aria-label="Rule quantity"
                    :disabled="readonly"
                    :placeholder="row.action === 'SCALE' ? '0.5000' : '10.0000'"
                    class="mt-1 w-full px-3 py-2 rounded-lg bg-white/70 border text-sm font-normal outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                    :class="rowError(index, 'qty') ? 'border-error' : 'border-white/70'"
                  />
                  <span v-if="rowError(index, 'qty')" class="mt-1 block text-[10px] text-error normal-case tracking-normal">
                    {{ rowError(index, 'qty') }}
                  </span>
                </label>

                <label
                  v-if="['ADD', 'REPLACE'].includes(row.action)"
                  class="text-[10px] font-bold uppercase tracking-widest text-text-secondary"
                >
                  Unit
                  <select
                    v-model="row.unit_id"
                    aria-label="Rule unit"
                    :disabled="readonly || lookupsDisabled"
                    class="mt-1 w-full px-3 py-2 rounded-lg bg-white/70 border text-sm font-normal outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                    :class="rowError(index, 'unit_id') ? 'border-error' : 'border-white/70'"
                  >
                    <option value="">Select...</option>
                    <option v-for="unit in units" :key="unit.id" :value="unit.id">
                      {{ unit.code }} - {{ unit.name }}
                    </option>
                  </select>
                  <span v-if="rowError(index, 'unit_id')" class="mt-1 block text-[10px] text-error normal-case tracking-normal">
                    {{ rowError(index, 'unit_id') }}
                  </span>
                </label>
              </div>

              <p class="text-[10px] text-text-secondary">{{ impactHint(row.action) }}</p>
            </fieldset>

            <button
              v-if="!readonly"
              type="button"
              :disabled="!canAddRule"
              class="w-full px-5 py-2.5 rounded-xl border border-dashed border-custom-border text-sm font-semibold hover:bg-white/60 transition disabled:opacity-40 disabled:cursor-not-allowed"
              @click="addRule"
            >
              + Add rule
            </button>
          </div>

          <div class="px-6 py-4 border-t border-white/60 flex justify-end gap-3 shrink-0">
            <button
              type="button"
              :disabled="isLoading"
              class="px-5 py-2.5 rounded-xl border border-custom-border text-sm font-semibold hover:bg-white/60 transition disabled:opacity-50"
              @click="handleClose"
            >
              Cancel
            </button>
            <button
              v-if="!readonly"
              type="button"
              :disabled="isLoading || !canSave"
              class="px-5 py-2.5 rounded-xl bg-primary text-white text-sm font-bold shadow hover:opacity-90 transition disabled:opacity-50 disabled:cursor-not-allowed"
              @click="save"
            >
              {{ isLoading ? 'Saving...' : 'Save rules' }}
            </button>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
