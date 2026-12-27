import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { toMinorUnits, fromMinorUnits } from '@shared/utils/money';
import type {
  PosCatalogProduct,
  PosCatalogVariant,
  PosModifierGroup,
  PosModifierOption,
} from '@shared/types/posCatalog';

export interface CartLineModifierSnapshot {
  modifier_option_id: number;
  group_name: string;
  option_name: string;
  price_delta: string;
}

export interface CartLine {
  /** variant id + sorted selected option ids */
  lineKey: string;
  variantId: number;
  productId: number;
  productName: string;
  variantName: string;
  /** Channel price + option deltas, 2-decimal string. */
  unitPrice: string;
  optionIds: number[];
  optionNames: string[];
  qty: number;
  /** Offline snapshot metadata (optional for legacy tests). */
  sku?: string;
  isTaxable?: boolean;
  isServiceChargeable?: boolean;
  unitBasePrice?: string;
  unitModifiersTotal?: string;
  modifiers?: CartLineModifierSnapshot[];
}

/**
 * In-memory POS cart for v1 (no sessionStorage yet).
 *
 * Totals are summed as BigInt minor units; an item that is not orderable on
 * the channel can never enter the cart. Cleared on logout, shift change and
 * channel switch (the page asks for confirmation first).
 */
export const useCartStore = defineStore('cart', () => {
  const lines = ref<CartLine[]>([]);

  const subtotalMinor = computed(() =>
    lines.value.reduce((sum, line) => sum + toMinorUnits(line.unitPrice) * BigInt(line.qty), 0n),
  );

  const subtotal = computed(() => fromMinorUnits(subtotalMinor.value));

  const itemCount = computed(() => lines.value.reduce((sum, line) => sum + line.qty, 0));

  const lineKey = (variantId: number, optionIds: number[]): string =>
    `${variantId}:${[...optionIds].sort((a, b) => a - b).join(',')}`;

  const add = (
    product: PosCatalogProduct,
    variant: PosCatalogVariant,
    options: PosModifierOption[] = [],
    groups: PosModifierGroup[] = [],
  ): boolean => {
    if (!variant.is_orderable || variant.status !== 'available') {
      return false;
    }

    const optionIds = options.map((option) => option.id);
    const key = lineKey(variant.id, optionIds);
    const existing = lines.value.find((line) => line.lineKey === key);

    if (existing !== undefined) {
      existing.qty += 1;
      return true;
    }

    const unitModifiersMinor = options.reduce(
      (sum: bigint, option: PosModifierOption) => sum + toMinorUnits(option.price_delta),
      0n,
    );
    const unitMinor = toMinorUnits(variant.price) + unitModifiersMinor;
    const modifierSnapshots = options.map((option) => {
      const group = groups.find((candidate) =>
        candidate.options.some((candidateOption) => candidateOption.id === option.id),
      );

      return {
        modifier_option_id: option.id,
        group_name: group?.name ?? '',
        option_name: option.name,
        price_delta: option.price_delta,
      };
    });

    lines.value.push({
      lineKey: key,
      variantId: variant.id,
      productId: product.id,
      productName: product.name,
      variantName: variant.name,
      unitPrice: fromMinorUnits(unitMinor),
      optionIds: [...optionIds].sort((a, b) => a - b),
      optionNames: options.map((option) => option.name),
      qty: 1,
      sku: variant.sku,
      isTaxable: Boolean(product.is_taxable),
      isServiceChargeable: Boolean(product.is_service_chargeable),
      unitBasePrice: variant.price,
      unitModifiersTotal: fromMinorUnits(unitModifiersMinor),
      modifiers: modifierSnapshots,
    });

    return true;
  };

  const increment = (key: string): void => {
    const line = lines.value.find((item) => item.lineKey === key);
    if (line !== undefined) line.qty += 1;
  };

  const decrement = (key: string): void => {
    const index = lines.value.findIndex((item) => item.lineKey === key);
    const line = lines.value[index];

    if (line === undefined) return;

    if (line.qty <= 1) {
      lines.value.splice(index, 1);
      return;
    }

    line.qty -= 1;
  };

  const remove = (key: string): void => {
    lines.value = lines.value.filter((line) => line.lineKey !== key);
  };

  const clear = (): void => {
    lines.value = [];
  };

  return { lines, subtotalMinor, subtotal, itemCount, add, increment, decrement, remove, clear };
});
