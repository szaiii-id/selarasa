import { calculateCashRounding, type CashRoundingMode } from '@shared/utils/paymentRounding';
import { fromMinorUnits, toMinorUnits } from '@shared/utils/money';
import type { OrderQuote, OrderQuoteItem } from '@shared/types/order';
import type { PosCatalogVariant } from '@shared/types/posCatalog';
import type { CartLine } from '@/features/cashier/stores/cartStore';
import type {
  OfflineBootstrap,
  OfflineCatalogProduct,
  OfflineOrderItemPayload,
  OfflineOrderModifier,
  OfflinePaymentMethod,
} from '../types';

const roundHalfUp = (numerator: bigint, denominator: bigint): bigint => {
  if (denominator <= 0n) return 0n;
  const quotient = numerator / denominator;
  const remainder = numerator % denominator;

  return remainder * 2n >= denominator ? quotient + 1n : quotient;
};

const rateHundredths = (value: string): bigint => {
  try {
    return toMinorUnits(value);
  } catch {
    return 0n;
  }
};

const percentOf = (amountSen: bigint, rateHundredthsValue: bigint): bigint =>
  roundHalfUp(amountSen * rateHundredthsValue, 10000n);

const inclusiveTaxOf = (amountSen: bigint, rateHundredthsValue: bigint): bigint =>
  roundHalfUp(amountSen * rateHundredthsValue, 10000n + rateHundredthsValue);

const findSnapshotVariant = (
  bootstrap: OfflineBootstrap,
  channelId: number,
  variantId: number,
): { product: OfflineCatalogProduct; variant: PosCatalogVariant } | null => {
  const catalog = bootstrap.catalogs[String(channelId)] ?? bootstrap;
  const products = catalog.products ?? [];

  for (const product of products) {
    const variant = product.variants.find((item) => item.id === variantId);
    if (variant !== undefined) return { product, variant };
  }

  return null;
};

export const channelTaxConfig = (bootstrap: OfflineBootstrap, channelId: number) => {
  const channel = bootstrap.channels.find((item) => item.id === channelId);

  return channel?.tax_config ?? bootstrap.tax_config;
};

const modifierSnapshotsForLine = (
  line: CartLine,
  snapshot: { product: OfflineCatalogProduct; variant: PosCatalogVariant } | null,
): OfflineOrderModifier[] => {
  if (line.modifiers !== undefined && line.modifiers.length > 0) {
    return line.modifiers;
  }

  if (snapshot === null) return [];

  const result: OfflineOrderModifier[] = [];
  const wanted = new Set(line.optionIds);

  for (const group of snapshot.variant.modifier_groups) {
    for (const option of group.options) {
      if (!wanted.has(option.id)) continue;
      result.push({
        modifier_option_id: option.id,
        group_name: group.name,
        option_name: option.name,
        price_delta: option.price_delta,
      });
    }
  }

  return result;
};

/**
 * Mirror of backend OrderPricingService + ChannelTaxService using integer
 * minor units (BigInt) for an offline quote. The arithmetic matches the
 * server's BcMath half-up rounding exactly.
 */
export const buildOfflineQuote = (params: {
  bootstrap: OfflineBootstrap;
  channelId: number;
  lines: CartLine[];
}): OrderQuote | null => {
  const { bootstrap, channelId, lines } = params;
  const channel = bootstrap.channels.find((item) => item.id === channelId);

  if (channel === undefined || lines.length === 0) return null;

  const taxConfig = channelTaxConfig(bootstrap, channelId);
  const taxRate = rateHundredths(taxConfig.tax_rate_percent);
  const serviceRate = rateHundredths(taxConfig.service_charge_rate_percent);

  const groups = new Map<string, { serviceable: boolean; taxable: boolean; amountSen: bigint }>();
  const items: OrderQuoteItem[] = [];
  let subtotalSen = 0n;

  for (const line of lines) {
    const snapshot = findSnapshotVariant(bootstrap, channelId, line.variantId);
    const modifiers = modifierSnapshotsForLine(line, snapshot);
    const basePrice = line.unitBasePrice ?? snapshot?.variant.price ?? line.unitPrice;
    const modifiersTotal =
      line.unitModifiersTotal ??
      fromMinorUnits(
        modifiers.reduce((sum, modifier) => sum + toMinorUnits(modifier.price_delta), 0n),
      );
    const lineSubtotalSen = toMinorUnits(line.unitPrice) * BigInt(line.qty);
    const lineSubtotal = fromMinorUnits(lineSubtotalSen);
    const isTaxable = line.isTaxable ?? Boolean(snapshot?.product.is_taxable);
    const isServiceChargeable = line.isServiceChargeable ?? Boolean(snapshot?.product.is_service_chargeable);

    subtotalSen += lineSubtotalSen;

    const groupKey = `${isServiceChargeable ? 1 : 0}|${isTaxable ? 1 : 0}`;
    const existing = groups.get(groupKey);
    if (existing === undefined) {
      groups.set(groupKey, { serviceable: isServiceChargeable, taxable: isTaxable, amountSen: lineSubtotalSen });
    } else {
      existing.amountSen += lineSubtotalSen;
    }

    items.push({
      variant_id: line.variantId,
      product_name: line.productName,
      variant_name: line.variantName,
      quantity: line.qty,
      unit_base_price: basePrice,
      unit_modifiers_total: modifiersTotal,
      unit_price: line.unitPrice,
      line_subtotal: lineSubtotal,
      modifiers,
    });
  }

  let serviceChargeSen = 0n;
  let itemTaxSen = 0n;
  let serviceChargeTaxSen = 0n;

  for (const group of groups.values()) {
    const groupServiceChargeSen = group.serviceable ? percentOf(group.amountSen, serviceRate) : 0n;
    serviceChargeSen += groupServiceChargeSen;

    if (!group.taxable) continue;

    itemTaxSen += taxConfig.tax_inclusive
      ? inclusiveTaxOf(group.amountSen, taxRate)
      : percentOf(group.amountSen, taxRate);

    if (taxConfig.service_charge_taxable) {
      serviceChargeTaxSen += percentOf(groupServiceChargeSen, taxRate);
    }
  }

  const taxSen = itemTaxSen + serviceChargeTaxSen;
  const grandTotalSen = taxConfig.tax_inclusive
    ? subtotalSen + serviceChargeSen + serviceChargeTaxSen
    : subtotalSen + serviceChargeSen + taxSen;

  return {
    channel: {
      id: channel.id,
      code: channel.code,
      name: channel.name,
      type: 'direct',
    },
    channel_config_hash: `offline:${bootstrap.catalog_version}:${channelId}`,
    tax_inclusive: taxConfig.tax_inclusive,
    subtotal_amount: fromMinorUnits(subtotalSen),
    service_charge_amount: fromMinorUnits(serviceChargeSen),
    item_tax_amount: fromMinorUnits(itemTaxSen),
    service_charge_tax_amount: fromMinorUnits(serviceChargeTaxSen),
    tax_amount: fromMinorUnits(taxSen),
    rounding_amount: '0.00',
    grand_total: fromMinorUnits(grandTotalSen),
    items,
    offline: true,
    payment_policy: {
      cash_rounding_mode: bootstrap.payment_config.cash_rounding_mode,
      enabled_payment_methods: bootstrap.payment_methods,
      require_reference_for_edc: bootstrap.payment_config.require_reference_for_edc,
      require_reference_for_transfer: false,
      max_split_payments: bootstrap.payment_config.max_split_payments,
      qris_mode: 'manual_static',
      gateway_enabled: false,
      gateway_provider: null,
    },
  };
};

export const buildOfflineOrderItems = (params: {
  bootstrap: OfflineBootstrap;
  channelId: number;
  quote: OrderQuote;
  lines: CartLine[];
}): OfflineOrderItemPayload[] => {
  const { bootstrap, channelId, quote, lines } = params;

  return quote.items.map((item, index) => {
    const line = lines[index];
    const snapshot = findSnapshotVariant(bootstrap, channelId, item.variant_id);
    const modifiers = item.modifiers.map((modifier) => ({
      modifier_option_id: modifier.modifier_option_id,
      group_name: modifier.group_name,
      option_name: modifier.option_name,
      price_delta: modifier.price_delta,
    }));

    return {
      variant_id: item.variant_id,
      quantity: item.quantity,
      product_name: item.product_name,
      variant_name: item.variant_name,
      sku: line?.sku ?? snapshot?.variant.sku ?? '',
      unit_base_price: item.unit_base_price,
      unit_modifiers_total: item.unit_modifiers_total,
      unit_price: item.unit_price,
      line_subtotal: item.line_subtotal,
      is_taxable: line?.isTaxable ?? Boolean(snapshot?.product.is_taxable),
      is_service_chargeable:
        line?.isServiceChargeable ?? Boolean(snapshot?.product.is_service_chargeable),
      selected_option_ids: [...new Set(modifiers.map((modifier) => modifier.modifier_option_id))].sort(
        (a, b) => a - b,
      ),
      modifiers,
      notes: null,
    };
  });
};

export const computeOfflineRounding = (
  grandTotal: string,
  payments: Array<{ payment_method: string; amount: string }>,
  roundingMode: CashRoundingMode,
): { roundingAmount: string; totalPaid: string } => {
  const grandSen = toMinorUnits(grandTotal);
  const cash = payments.find((payment) => payment.payment_method === 'cash');

  if (cash === undefined) {
    return { roundingAmount: '0.00', totalPaid: fromMinorUnits(grandSen) };
  }

  const nonCashSen = payments
    .filter((payment) => payment.payment_method !== 'cash')
    .reduce((sum, payment) => sum + toMinorUnits(payment.amount), 0n);
  const remainder = grandSen - nonCashSen;
  const rounding = calculateCashRounding(fromMinorUnits(remainder > 0n ? remainder : 0n), roundingMode);

  return {
    roundingAmount: rounding.roundingAmount,
    totalPaid: fromMinorUnits(grandSen + toMinorUnits(rounding.roundingAmount)),
  };
};

export const offlinePaymentMethods = (bootstrap: OfflineBootstrap): OfflinePaymentMethod[] => {
  const allowed: OfflinePaymentMethod[] = ['cash', 'edc_debit', 'edc_credit'];

  return bootstrap.payment_methods.filter((method): method is OfflinePaymentMethod =>
    (allowed as string[]).includes(method),
  );
};
