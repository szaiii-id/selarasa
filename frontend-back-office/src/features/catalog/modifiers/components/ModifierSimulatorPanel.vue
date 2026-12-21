<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { storeToRefs } from 'pinia';
import { useModifierStore } from '../stores/modifierStore';
import { useModifierSimulationStore } from '../stores/modifierSimulationStore';
import { useCurrencyFormat } from '@/shared/composables/useCurrencyFormat';
import type {
  ModifierGroup,
  ModifierOption,
  ProductModifierAttachment,
} from '../types/modifier';

type OptionWithGroup = ModifierOption & { group: ModifierGroup };

const modifierStore = useModifierStore();
const simulationStore = useModifierSimulationStore();
const { formatCurrency } = useCurrencyFormat();

const { variants, result, isLoading, errorMessage, validationErrors } =
  storeToRefs(simulationStore);

const selectedVariantId = ref<number | ''>('');
const attachedGroups = ref<ModifierGroup[]>([]);
const attachments = ref<ProductModifierAttachment[]>([]);
const selectedOptionIds = ref<number[]>([]);

const selectedVariant = computed(() =>
  variants.value.find((variant) => variant.id === Number(selectedVariantId.value)),
);

const attachmentByGroup = computed(
  () => new Map(attachments.value.map((attachment) => [attachment.modifier_group_id, attachment])),
);

const optionsWithGroup = computed<OptionWithGroup[]>(() =>
  attachedGroups.value.flatMap((group) =>
    (group.options ?? []).map((option) => ({ ...option, group })),
  ),
);

const optionsForGroup = (group: ModifierGroup): OptionWithGroup[] =>
  optionsWithGroup.value.filter((option) => option.group.id === group.id);

const effectiveMin = (group: ModifierGroup): number =>
  attachmentByGroup.value.get(group.id)?.effective_min_select ?? group.min_select;

const effectiveMax = (group: ModifierGroup): number =>
  attachmentByGroup.value.get(group.id)?.effective_max_select ?? group.max_select;

const countForGroup = (groupId: number): number =>
  selectedOptionIds.value.filter(
    (id) => optionsWithGroup.value.find((option) => option.id === id)?.group.id === groupId,
  ).length;

const isSelected = (option: ModifierOption): boolean => selectedOptionIds.value.includes(option.id);

const isDisabled = (option: OptionWithGroup): boolean => {
  if (isSelected(option)) return false;
  return countForGroup(option.group.id) >= effectiveMax(option.group);
};

const toggleOption = (option: ModifierOption): void => {
  const index = selectedOptionIds.value.indexOf(option.id);

  if (index >= 0) {
    selectedOptionIds.value.splice(index, 1);
  } else {
    selectedOptionIds.value.push(option.id);
  }
};

const loadVariant = async (): Promise<void> => {
  selectedOptionIds.value = [];
  attachedGroups.value = [];
  attachments.value = [];
  simulationStore.reset();

  if (!selectedVariant.value) return;

  await modifierStore.fetchProductAttachments(selectedVariant.value.product_id);
  attachments.value = [...modifierStore.productAttachments];

  const details = await Promise.all(
    attachments.value.map((attachment) => modifierStore.fetchGroupDetail(attachment.modifier_group_id)),
  );

  attachedGroups.value = details.filter((group): group is ModifierGroup => group !== null);
};

const runSimulation = async (): Promise<void> => {
  if (selectedVariantId.value === '') return;

  await simulationStore.simulate({
    variant_id: Number(selectedVariantId.value),
    selected_option_ids: [...selectedOptionIds.value],
  });
};

const money = (value: string | null | undefined): string =>
  value === null || value === undefined ? '–' : formatCurrency(Number(value));

const percent = (value: string | null | undefined): string =>
  value === null || value === undefined
    ? '–'
    : `${new Intl.NumberFormat('id-ID', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
      }).format(Number(value))}%`;

const statusTone = (status: string): string => {
  if (['healthy', 'complete'].includes(status)) return 'bg-success/10 text-success';
  if (['warning'].includes(status)) return 'bg-warning/10 text-warning';
  if (['negative'].includes(status)) return 'bg-error/10 text-error';
  return 'bg-black/5 text-text-secondary';
};

watch(selectedVariantId, loadVariant);

onMounted(() => {
  simulationStore.fetchVariants();
});
</script>

<template>
  <div class="grid gap-4 xl:grid-cols-2">
    <!-- Selection -->
    <div class="bg-surface/40 backdrop-blur-xl border border-white/60 rounded-3xl shadow-sm p-5 space-y-4">
      <div>
        <h2 class="text-base font-bold">Modifier simulator</h2>
        <p class="text-xs text-text-secondary mt-0.5">
          Pick a variant and options to see the resulting HPP, price and margin.
        </p>
      </div>

      <div>
        <label for="simulator-variant" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
          Variant
        </label>
        <select
          id="simulator-variant"
          v-model="selectedVariantId"
          class="w-full px-4 py-2.5 rounded-xl bg-white/60 border border-white/70 text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
        >
          <option value="">Select a variant...</option>
          <option v-for="variant in variants" :key="variant.id" :value="variant.id">
            {{ variant.product_name }} - {{ variant.name }} ({{ variant.sku }})
          </option>
        </select>
      </div>

      <p v-if="selectedVariantId === ''" class="text-sm text-text-secondary py-6 text-center">
        Select a variant to load its attached modifier groups.
      </p>

      <p v-else-if="attachedGroups.length === 0" class="text-sm text-text-secondary py-6 text-center">
        This product has no modifier groups attached.
      </p>

      <div v-else class="space-y-4">
        <fieldset v-for="group in attachedGroups" :key="group.id" class="space-y-2">
          <legend class="text-xs font-bold flex flex-wrap items-center gap-2">
            {{ group.name }}
            <span class="text-[10px] font-normal text-text-secondary">
              ({{ effectiveMin(group) }} - {{ effectiveMax(group) }} required/allowed,
              {{ countForGroup(group.id) }} selected)
            </span>
          </legend>

          <div class="flex flex-wrap gap-2">
            <label
              v-for="option in optionsForGroup(group)"
              :key="option.id"
              class="inline-flex items-center gap-2 px-3 py-2 rounded-xl border text-xs font-medium select-none"
              :class="[
                isSelected(option) ? 'bg-primary/10 border-primary/30 text-primary' : 'bg-white/50 border-white/70',
                isDisabled(option) ? 'opacity-40 cursor-not-allowed' : 'cursor-pointer',
              ]"
            >
              <input
                type="checkbox"
                class="w-3.5 h-3.5 accent-primary"
                :checked="isSelected(option)"
                :disabled="isDisabled(option)"
                @change="toggleOption(option)"
              />
              <span>{{ option.name }}</span>
              <span v-if="option.outlet_settings?.[0]?.price_delta" class="text-[10px] tabular-nums">
                +{{ formatCurrency(Number(option.outlet_settings[0].price_delta)) }}
              </span>
              <span
                v-else
                class="text-[10px] text-warning"
                title="No outlet price for this option"
              >
                no price
              </span>
            </label>
          </div>
        </fieldset>

        <button
          type="button"
          :disabled="isLoading"
          class="w-full px-5 py-2.5 rounded-xl bg-primary text-white text-sm font-bold shadow hover:opacity-90 transition disabled:opacity-50"
          @click="runSimulation"
        >
          {{ isLoading ? 'Simulating...' : 'Simulate' }}
        </button>
      </div>

      <div
        v-if="errorMessage"
        role="alert"
        class="p-3 rounded-xl bg-error/10 border border-error/20 text-xs text-error"
      >
        {{ errorMessage }}
      </div>

      <div
        v-if="validationErrors.selected_option_ids"
        role="alert"
        class="p-3 rounded-xl bg-error/10 border border-error/20 text-xs text-error space-y-1"
      >
        <p v-for="message in validationErrors.selected_option_ids" :key="message">{{ message }}</p>
      </div>
    </div>

    <!-- Result -->
    <div class="bg-surface/40 backdrop-blur-xl border border-white/60 rounded-3xl shadow-sm p-5 space-y-4">
      <h2 class="text-base font-bold">Result</h2>

      <p v-if="!result" class="text-sm text-text-secondary py-10 text-center">
        Run a simulation to see the composition and margin.
      </p>

      <template v-else>
        <div class="grid grid-cols-2 gap-3">
          <div class="p-3 rounded-2xl bg-white/50 border border-white/70">
            <p class="text-[10px] uppercase tracking-widest text-text-secondary font-bold">Total HPP</p>
            <p class="text-lg font-bold tabular-nums mt-1">{{ money(result.summary.total_hpp) }}</p>
          </div>
          <div class="p-3 rounded-2xl bg-white/50 border border-white/70">
            <p class="text-[10px] uppercase tracking-widest text-text-secondary font-bold">Outlet price</p>
            <p class="text-lg font-bold tabular-nums mt-1">{{ money(result.summary.outlet_price) }}</p>
          </div>
          <div class="p-3 rounded-2xl bg-white/50 border border-white/70">
            <p class="text-[10px] uppercase tracking-widest text-text-secondary font-bold">Gross margin</p>
            <p class="text-lg font-bold tabular-nums mt-1">{{ money(result.summary.gross_margin) }}</p>
          </div>
          <div class="p-3 rounded-2xl bg-white/50 border border-white/70">
            <p class="text-[10px] uppercase tracking-widest text-text-secondary font-bold">Food cost</p>
            <p class="text-lg font-bold tabular-nums mt-1">{{ percent(result.summary.food_cost_percent) }}</p>
            <p class="text-[10px] text-text-secondary">target {{ percent(result.summary.target_food_cost_percent) }}</p>
          </div>
        </div>

        <div class="flex flex-wrap gap-2">
          <span class="px-2.5 py-1 rounded-full text-[10px] font-bold uppercase" :class="statusTone(result.summary.cost_status)">
            cost: {{ result.summary.cost_status }}
          </span>
          <span class="px-2.5 py-1 rounded-full text-[10px] font-bold uppercase" :class="statusTone(result.summary.margin_status)">
            margin: {{ result.summary.margin_status }}
          </span>
        </div>

        <dl class="text-xs grid grid-cols-2 gap-x-4 gap-y-1">
          <dt class="text-text-secondary">Base price</dt>
          <dd class="text-right tabular-nums">{{ money(result.summary.base_price) }}</dd>
          <dt class="text-text-secondary">Option deltas</dt>
          <dd class="text-right tabular-nums">{{ money(result.summary.price_delta_total) }}</dd>
          <dt class="text-text-secondary">Known HPP subtotal</dt>
          <dd class="text-right tabular-nums">{{ money(result.summary.known_hpp_subtotal) }}</dd>
        </dl>

        <div v-if="result.unavailable_options.length > 0" class="p-3 rounded-xl bg-warning/10 border border-warning/20 text-xs text-warning space-y-1">
          <p class="font-bold">Unavailable options (still simulated):</p>
          <p v-for="option in result.unavailable_options" :key="option.id">
            {{ option.name }}<span v-if="option.reason"> - {{ option.reason }}</span>
          </p>
        </div>

        <div v-if="result.summary.uncosted_materials.length > 0" class="p-3 rounded-xl bg-warning/10 border border-warning/20 text-xs text-warning">
          Uncostoed materials: {{ result.summary.uncosted_materials.join(', ') }}
        </div>

        <div>
          <h3 class="text-xs font-bold uppercase tracking-widest text-text-secondary mb-2">
            Final composition
          </h3>
          <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
              <caption class="sr-only">Simulated composition</caption>
              <thead class="text-[10px] uppercase tracking-widest text-text-secondary border-b border-white/60">
                <tr>
                  <th scope="col" class="py-2 font-bold">Material</th>
                  <th scope="col" class="py-2 font-bold text-right">Net</th>
                  <th scope="col" class="py-2 font-bold text-right">Gross</th>
                  <th scope="col" class="py-2 font-bold text-right">Line HPP</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="component in result.components" :key="component.raw_material_id" class="border-b border-white/40 last:border-0">
                  <td class="py-2">
                    {{ component.raw_material_name }}
                    <span class="text-text-secondary">({{ component.raw_material_sku }})</span>
                  </td>
                  <td class="py-2 text-right tabular-nums">{{ component.net_qty_base }} {{ component.base_unit_code }}</td>
                  <td class="py-2 text-right tabular-nums">{{ component.gross_qty_base }} {{ component.base_unit_code }}</td>
                  <td class="py-2 text-right tabular-nums">
                    {{ component.cost_available ? money(component.line_hpp) : 'no WAC' }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </template>
    </div>
  </div>
</template>
