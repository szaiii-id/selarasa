<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { formatCurrency } from '../utils/format';
import type {
  SelfOrderCartLine,
  SelfOrderModifierGroup,
  SelfOrderModifierOption,
  SelfOrderProduct,
  SelfOrderVariant,
} from '../types/selfOrder';

const props = defineProps<{
  product: SelfOrderProduct | null;
}>();

const emit = defineEmits<{
  close: [];
  add: [line: Omit<SelfOrderCartLine, 'key'>];
}>();

const selectedVariantRef = ref<string>('');
const selectedModifiers = ref<Record<string, string[]>>({});
const qty = ref<number>(1);
const itemNote = ref<string>('');
const imageFailed = ref(false);

const toCents = (value: string): number => Math.round(Number(value) * 100);
const fromCents = (cents: number): string => (cents / 100).toFixed(2);

const selectedVariant = computed<SelfOrderVariant | null>(() => {
  if (!props.product) return null;
  return (
    props.product.variants.find((variant) => variant.variant_ref === selectedVariantRef.value) ??
    props.product.variants.find((variant) => variant.is_available) ??
    props.product.variants[0] ??
    null
  );
});

const resetSelection = (): void => {
  imageFailed.value = false;
  qty.value = 1;
  itemNote.value = '';
  selectedModifiers.value = {};
  if (!props.product) {
    selectedVariantRef.value = '';
    return;
  }
  const next = props.product.variants.find((variant) => variant.is_available) ?? props.product.variants[0];
  selectedVariantRef.value = next?.variant_ref ?? '';
};

watch(
  () => props.product,
  () => resetSelection(),
  { immediate: true },
);

watch(selectedVariantRef, () => {
  selectedModifiers.value = {};
});

const selectedFor = (group: SelfOrderModifierGroup): string[] =>
  selectedModifiers.value[group.modifier_group_ref] ?? [];

const groupCount = (group: SelfOrderModifierGroup): number => selectedFor(group).length;

const isSelected = (group: SelfOrderModifierGroup, option: SelfOrderModifierOption): boolean =>
  selectedFor(group).includes(option.modifier_ref);

const optionDisabled = (
  group: SelfOrderModifierGroup,
  option: SelfOrderModifierOption,
): boolean => {
  if (!option.is_available) return true;
  if (isSelected(group, option)) return false;
  const count = groupCount(group);
  return group.selection_type === 'multiple' || group.max_select > 1
    ? count >= group.max_select
    : count >= 1;
};

const toggleOption = (group: SelfOrderModifierGroup, option: SelfOrderModifierOption): void => {
  if (!option.is_available) return;
  const current = [...selectedFor(group)];
  const index = current.indexOf(option.modifier_ref);
  const single = group.selection_type !== 'multiple' && group.max_select <= 1;

  if (index >= 0) {
    if (single && current.length <= group.min_select) return;
    current.splice(index, 1);
  } else if (single) {
    current.splice(0, current.length, option.modifier_ref);
  } else {
    if (current.length >= group.max_select) return;
    current.push(option.modifier_ref);
  }

  selectedModifiers.value = {
    ...selectedModifiers.value,
    [group.modifier_group_ref]: current,
  };
};

const groupsValid = computed<boolean>(() => {
  const variant = selectedVariant.value;
  if (!variant) return false;
  return variant.modifier_groups.every((group) => {
    const count = groupCount(group);
    return count >= group.min_select && count <= group.max_select;
  });
});

const selectedOptionModels = computed<Array<{ group: SelfOrderModifierGroup; option: SelfOrderModifierOption }>>(() => {
  const variant = selectedVariant.value;
  if (!variant) return [];
  const result: Array<{ group: SelfOrderModifierGroup; option: SelfOrderModifierOption }> = [];

  for (const group of variant.modifier_groups) {
    for (const ref of selectedFor(group)) {
      const option = group.options.find((item) => item.modifier_ref === ref);
      if (option) result.push({ group, option });
    }
  }

  return result;
});

const modifiersTotalCents = computed<number>(() =>
  selectedOptionModels.value.reduce((total, item) => total + toCents(item.option.price_delta), 0),
);

const unitTotalCents = computed<number>(() => {
  const base = selectedVariant.value ? toCents(selectedVariant.value.price) : 0;
  return base + modifiersTotalCents.value;
});

const lineTotalCents = computed<number>(() => unitTotalCents.value * qty.value);

const canAdd = computed<boolean>(
  () =>
    props.product !== null &&
    selectedVariant.value !== null &&
    selectedVariant.value.is_available &&
    groupsValid.value &&
    qty.value >= 1 &&
    qty.value <= 99,
);

const adjustQty = (delta: number): void => {
  qty.value = Math.min(99, Math.max(1, qty.value + delta));
};

const close = (): void => {
  emit('close');
};

const addToCart = (): void => {
  if (!props.product || !selectedVariant.value || !canAdd.value) return;

  emit('add', {
    product_ref: props.product.product_ref,
    variant_ref: selectedVariant.value.variant_ref,
    name: props.product.name,
    variant_name: selectedVariant.value.name,
    unit_price: selectedVariant.value.price,
    modifiers: selectedOptionModels.value.map(({ option }) => ({
      modifier_ref: option.modifier_ref,
      name: option.name,
      price_delta: option.price_delta,
    })),
    modifiers_total: fromCents(modifiersTotalCents.value),
    qty: qty.value,
    item_note: itemNote.value.trim() === '' ? null : itemNote.value.trim().slice(0, 180),
    line_total: fromCents(lineTotalCents.value),
  });
};
</script>

<template>
  <div
    v-if="product"
    class="fixed inset-0 z-50 flex items-end justify-center bg-black/45 p-0 sm:items-center sm:p-4"
    role="dialog"
    aria-modal="true"
    :aria-label="`Detail ${product.name}`"
    data-testid="self-order-product-modal"
    @click.self="close"
  >
    <div class="flex max-h-[92vh] w-full max-w-lg flex-col overflow-hidden rounded-t-3xl bg-surface shadow-2xl sm:rounded-3xl">
      <div class="flex items-start justify-between gap-3 border-b border-custom-border px-5 py-4">
        <div class="min-w-0">
          <p class="text-[10px] font-bold uppercase tracking-[0.18em] text-text-secondary">Detail Menu</p>
          <h2 class="truncate text-lg font-black text-text-primary">{{ product.name }}</h2>
        </div>
        <button
          type="button"
          class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full border border-custom-border text-text-secondary hover:bg-background"
          aria-label="Tutup detail menu"
          @click="close"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
            <path stroke-linecap="round" d="M6 6l12 12M18 6L6 18" />
          </svg>
        </button>
      </div>

      <div class="flex-1 space-y-5 overflow-y-auto px-5 py-4">
        <div class="overflow-hidden rounded-2xl bg-background">
          <img
            v-if="product.image_url && !imageFailed"
            :src="product.image_url"
            :alt="product.name"
            class="aspect-[4/3] w-full object-cover"
            @error="imageFailed = true"
          />
          <div
            v-else
            class="flex aspect-[4/3] w-full items-center justify-center bg-primary/10 text-sm font-bold text-primary"
          >
            {{ product.name }}
          </div>
        </div>

        <p v-if="product.description" class="text-sm leading-relaxed text-text-secondary">
          {{ product.description }}
        </p>

        <section aria-label="Pilihan varian">
          <h3 class="mb-2 text-xs font-bold uppercase tracking-wide text-text-secondary">Varian</h3>
          <div class="grid gap-2">
            <button
              v-for="variant in product.variants"
              :key="variant.variant_ref"
              type="button"
              :disabled="!variant.is_available"
              class="flex items-center justify-between rounded-2xl border px-4 py-3 text-left transition-colors disabled:cursor-not-allowed disabled:opacity-50"
              :class="
                selectedVariantRef === variant.variant_ref
                  ? 'border-primary bg-primary/10'
                  : 'border-custom-border bg-background hover:bg-white'
              "
              :data-testid="`self-order-variant-${variant.variant_ref}`"
              @click="selectedVariantRef = variant.variant_ref"
            >
              <span class="text-sm font-bold text-text-primary">{{ variant.name }}</span>
              <span class="text-sm font-black tabular-nums text-primary">
                {{ variant.is_available ? formatCurrency(variant.price) : 'Habis' }}
              </span>
            </button>
          </div>
        </section>

        <section
          v-for="group in selectedVariant?.modifier_groups ?? []"
          :key="group.modifier_group_ref"
          :aria-label="group.name"
        >
          <div class="mb-2 flex items-center justify-between gap-2">
            <h3 class="text-xs font-bold uppercase tracking-wide text-text-secondary">{{ group.name }}</h3>
            <span class="rounded-full bg-background px-2 py-0.5 text-[10px] font-semibold text-text-secondary">
              {{ group.min_select > 0 ? 'Wajib' : 'Opsional' }} · {{ group.min_select }}–{{ group.max_select }}
            </span>
          </div>
          <div class="grid gap-2">
            <button
              v-for="option in group.options"
              :key="option.modifier_ref"
              type="button"
              :disabled="optionDisabled(group, option)"
              :aria-pressed="isSelected(group, option)"
              class="flex items-center justify-between gap-3 rounded-2xl border px-4 py-3 text-left transition-colors disabled:cursor-not-allowed disabled:opacity-45"
              :class="
                isSelected(group, option)
                  ? 'border-primary bg-primary/10'
                  : 'border-custom-border bg-background hover:bg-white'
              "
              :data-testid="`self-order-option-${option.modifier_ref}`"
              @click="toggleOption(group, option)"
            >
              <span class="flex items-center gap-2 text-sm font-semibold text-text-primary">
                <span
                  class="flex h-4 w-4 shrink-0 items-center justify-center border"
                  :class="[
                    group.selection_type === 'multiple' || group.max_select > 1
                      ? 'rounded'
                      : 'rounded-full',
                    isSelected(group, option)
                      ? 'border-primary bg-primary text-white'
                      : 'border-custom-border bg-surface',
                  ]"
                >
                  <svg
                    v-if="isSelected(group, option)"
                    class="h-3 w-3"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="3"
                    aria-hidden="true"
                  >
                    <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" />
                  </svg>
                </span>
                <span>{{ option.name }}</span>
                <span v-if="!option.is_available" class="text-[10px] font-semibold text-error">Habis</span>
              </span>
              <span v-if="Number(option.price_delta) > 0" class="text-xs font-bold tabular-nums text-text-secondary">
                +{{ formatCurrency(option.price_delta) }}
              </span>
            </button>
          </div>
        </section>

        <section>
          <label for="self-order-item-note" class="mb-2 block text-xs font-bold uppercase tracking-wide text-text-secondary">
            Catatan item
          </label>
          <textarea
            id="self-order-item-note"
            v-model="itemNote"
            rows="2"
            maxlength="180"
            placeholder="Contoh: tanpa es, tidak pedas"
            class="w-full rounded-2xl border border-custom-border bg-background px-4 py-3 text-sm outline-none focus:border-primary"
          ></textarea>
        </section>

        <div class="flex items-center justify-between gap-3">
          <span class="text-sm font-bold text-text-primary">Jumlah</span>
          <div class="flex items-center gap-3 rounded-full border border-custom-border bg-background p-1">
            <button
              type="button"
              class="flex h-9 w-9 items-center justify-center rounded-full bg-surface text-lg font-bold text-text-primary shadow-sm disabled:opacity-40"
              :disabled="qty <= 1"
              aria-label="Kurangi jumlah"
              @click="adjustQty(-1)"
            >
              −
            </button>
            <span class="w-8 text-center text-base font-black tabular-nums text-text-primary" data-testid="self-order-qty">
              {{ qty }}
            </span>
            <button
              type="button"
              class="flex h-9 w-9 items-center justify-center rounded-full bg-surface text-lg font-bold text-text-primary shadow-sm disabled:opacity-40"
              :disabled="qty >= 99"
              aria-label="Tambah jumlah"
              @click="adjustQty(1)"
            >
              +
            </button>
          </div>
        </div>
      </div>

      <div class="border-t border-custom-border bg-surface p-4">
        <button
          type="button"
          class="flex w-full items-center justify-between gap-3 rounded-2xl bg-primary px-5 py-4 text-sm font-black text-white shadow-md transition-opacity disabled:cursor-not-allowed disabled:opacity-50"
          :disabled="!canAdd"
          data-testid="self-order-add-to-cart"
          @click="addToCart"
        >
          <span>{{ canAdd ? 'Tambah ke Pesanan' : 'Pilih varian & modifier wajib' }}</span>
          <span v-if="canAdd" class="tabular-nums">{{ formatCurrency(fromCents(lineTotalCents)) }}</span>
        </button>
      </div>
    </div>
  </div>
</template>
