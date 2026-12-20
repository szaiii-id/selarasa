<script setup lang="ts">
import { useCurrencyFormat } from '@/shared/composables/useCurrencyFormat';
import type {
  Product,
  ProductVariant,
} from '@/features/catalog/products/types/product';

defineProps<{
  product: Product | null;
  variants: ProductVariant[];
  isLoading: boolean;
  errorMessage: string | null;
  /** Last 409 from a default transfer, deactivate or delete. */
  conflictMessage: string | null;
  /** False for read-only roles (inventory): no add/edit/delete, no price column. */
  canWrite: boolean;
}>();

defineEmits<{
  (e: 'close'): void;
  (e: 'add'): void;
  (e: 'edit', variant: ProductVariant): void;
  (e: 'move-default', variant: ProductVariant): void;
  (e: 'toggle-active', variant: ProductVariant): void;
  (e: 'outlet-settings', variant: ProductVariant): void;
  (e: 'delete', variant: ProductVariant): void;
  (e: 'retry'): void;
  (e: 'dismiss-conflict'): void;
}>();

const { formatCurrency } = useCurrencyFormat();

/** Current outlet row of a variant; null means unassigned (never a fallback). */
const outletSettings = (variant: ProductVariant) => variant.outlet_settings[0] ?? null;

const outletLabel = (variant: ProductVariant): string => {
  const settings = outletSettings(variant);
  if (!settings) return 'Unassigned';
  return settings.is_available ? 'Available' : 'Unavailable';
};

/**
 * Outlet price only. Falls back to nothing: the template price is a separate
 * column and is never shown here when the outlet row is missing.
 */
const outletPriceLabel = (variant: ProductVariant): string => {
  const settings = outletSettings(variant);
  if (!settings) return 'Unassigned';
  if (settings.price === undefined) return 'Hidden';
  return formatCurrency(Number(settings.price));
};

const outletReason = (variant: ProductVariant): string | undefined =>
  outletSettings(variant)?.unavailable_reason ?? undefined;

const outletBadgeClass = (variant: ProductVariant): string => {
  const settings = outletSettings(variant);
  if (!settings) return 'bg-text-secondary/10 text-text-secondary border-text-secondary/20';
  return settings.is_available
    ? 'bg-success/10 text-success border-success/20'
    : 'bg-warning/10 text-warning border-warning/20';
};

const outletDotClass = (variant: ProductVariant): string => {
  const settings = outletSettings(variant);
  if (!settings) return 'bg-text-secondary';
  return settings.is_available ? 'bg-success' : 'bg-warning';
};
</script>

<template>
  <section
    v-if="product"
    aria-labelledby="variant-panel-title"
    class="bg-surface/40 backdrop-blur-xl border border-white/60 rounded-3xl shadow-sm overflow-hidden"
  >
    <!-- Header -->
    <div class="px-6 py-4 border-b border-white/60 flex flex-wrap items-center justify-between gap-3">
      <div class="min-w-0">
        <h2 id="variant-panel-title" class="text-sm font-bold flex items-center gap-2">
          <svg class="w-4 h-4 text-info" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M4 7h16M4 12h16M4 17h10" />
          </svg>
          Variants
          <span class="text-text-secondary font-medium truncate">· {{ product.name }}</span>
        </h2>
        <p class="text-[10px] text-text-secondary mt-0.5">
          {{
            canWrite
              ? 'Template prices apply to new variants; the outlet price and availability belong to the current outlet.'
              : 'Availability is shown for the current outlet; prices are visible to admins and managers.'
          }}
        </p>
      </div>

      <div class="flex items-center gap-2">
        <button
          v-if="canWrite"
          type="button"
          @click="$emit('add')"
          class="px-4 py-2 rounded-xl bg-info/10 text-info text-xs font-bold hover:bg-info/20 transition flex items-center gap-1.5"
        >
          <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" />
          </svg>
          Add variant
        </button>

        <button
          type="button"
          aria-label="Close variant panel"
          @click="$emit('close')"
          class="w-8 h-8 rounded-lg hover:bg-black/5 text-text-secondary flex items-center justify-center focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
        >
          <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
          </svg>
        </button>
      </div>
    </div>

    <!-- 409 conflict (default transfer / deactivate / delete guards) -->
    <div
      v-if="conflictMessage"
      role="alert"
      class="mx-6 mt-4 p-3 rounded-xl bg-error/10 border border-error/20 text-xs text-error flex gap-2 items-start"
    >
      <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
      </svg>
      <span class="flex-1">{{ conflictMessage }}</span>
      <button
        type="button"
        aria-label="Dismiss conflict message"
        class="shrink-0 p-0.5 rounded-md hover:bg-error/10 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-error/40"
        @click="$emit('dismiss-conflict')"
      >
        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
        </svg>
      </button>
    </div>

    <!-- Fetch error: a banner, so a 409 from an action never hides the table -->
    <div
      v-if="errorMessage"
      role="alert"
      class="mx-6 mt-4 p-3 rounded-xl bg-error/10 border border-error/20 text-xs text-error flex flex-wrap items-center gap-3"
    >
      <span class="flex-1">{{ errorMessage }}</span>
      <button
        type="button"
        @click="$emit('retry')"
        class="px-3 py-1.5 rounded-lg bg-error text-white text-[11px] font-bold hover:opacity-90 transition"
      >
        Try again
      </button>
    </div>

    <!-- Loading -->
    <div v-if="isLoading && variants.length === 0" class="p-8 text-center">
      <div class="inline-block w-7 h-7 rounded-full border-2 border-info border-t-transparent animate-spin" aria-hidden="true"></div>
      <p class="text-xs text-text-secondary mt-3">Loading variants…</p>
    </div>

    <!-- Empty -->
    <div v-else-if="variants.length === 0 && !errorMessage" class="p-8 text-center">
      <p class="text-sm font-bold">No variants yet</p>
      <p class="text-xs text-text-secondary mt-1">
        {{ canWrite ? 'Add a variant to start selling this product.' : 'This product has no variants.' }}
      </p>
    </div>

    <!-- Table -->
    <div v-else class="overflow-x-auto">
      <table class="w-full text-sm">
        <caption class="sr-only">Variants of {{ product.name }} with template price, outlet price, outlet availability and status</caption>
        <thead>
          <tr class="bg-white/40 text-text-secondary text-[10px] uppercase tracking-widest">
            <th scope="col" class="text-left px-6 py-3 font-bold">Variant</th>
            <th v-if="canWrite" scope="col" class="text-left px-6 py-3 font-bold w-28">Template price</th>
            <th v-if="canWrite" scope="col" class="text-left px-6 py-3 font-bold w-32">Outlet price</th>
            <th scope="col" class="text-left px-6 py-3 font-bold w-40">Outlet</th>
            <th scope="col" class="text-left px-6 py-3 font-bold w-28">Status</th>
            <th v-if="canWrite" scope="col" class="text-right px-6 py-3 font-bold w-64">Actions</th>
          </tr>
        </thead>

        <tbody class="divide-y divide-white/60">
          <tr v-for="variant in variants" :key="variant.id" class="hover:bg-white/40 transition">
            <!-- Variant -->
            <td class="px-6 py-3">
              <p class="font-bold flex items-center gap-2 flex-wrap">
                <span class="truncate">{{ variant.name }}</span>
                <span
                  v-if="variant.is_default"
                  class="px-1.5 py-0.5 rounded-md bg-primary/10 text-primary text-[9px] font-bold uppercase tracking-wider"
                >
                  Default
                </span>
              </p>
              <p class="text-[10px] text-text-secondary font-mono mt-0.5 truncate">
                {{ variant.sku }}
              </p>
            </td>

            <!-- Template price (hidden for inventory) -->
            <td v-if="canWrite" class="px-6 py-3 text-xs font-semibold tabular-nums">
              {{
                variant.default_price !== undefined
                  ? formatCurrency(Number(variant.default_price))
                  : 'Hidden'
              }}
            </td>

            <!-- Outlet price (hidden for inventory; never falls back to template) -->
            <td v-if="canWrite" class="px-6 py-3" data-testid="outlet-price">
              <p
                class="text-xs font-semibold tabular-nums"
                :class="{ 'text-text-secondary italic font-medium': !outletSettings(variant) }"
              >
                {{ outletPriceLabel(variant) }}
              </p>
            </td>

            <!-- Outlet availability -->
            <td class="px-6 py-3">
              <div class="flex flex-col items-start gap-1">
                <span
                  data-testid="outlet-status"
                  class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full border text-[10px] font-bold"
                  :class="outletBadgeClass(variant)"
                  :title="outletReason(variant) ?? 'Current outlet availability'"
                >
                  <span
                    class="w-1.5 h-1.5 rounded-full"
                    :class="outletDotClass(variant)"
                    aria-hidden="true"
                  ></span>
                  {{ outletLabel(variant) }}
                </span>

                <p
                  v-if="outletReason(variant)"
                  class="text-[10px] text-text-secondary max-w-[11rem] truncate"
                  :title="outletReason(variant)"
                >
                  {{ outletReason(variant) }}
                </p>

                <button
                  v-if="canWrite"
                  type="button"
                  @click="$emit('outlet-settings', variant)"
                  :aria-label="`Outlet settings for ${variant.name}`"
                  class="inline-flex items-center gap-1 px-2 py-1 rounded-lg border border-info/20 bg-info/5 text-info text-[10px] font-bold hover:bg-info/10 transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-info/40"
                >
                  <svg class="w-3 h-3" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                  </svg>
                  {{ outletSettings(variant) ? 'Edit outlet' : 'Assign outlet' }}
                </button>
              </div>
            </td>

            <!-- Status -->
            <td class="px-6 py-3">
              <div class="flex flex-col items-start gap-1">
                <span
                  class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full border text-[10px] font-bold"
                  :class="
                    variant.is_active
                      ? 'bg-success/10 text-success border-success/20'
                      : 'bg-text-secondary/10 text-text-secondary border-text-secondary/20'
                  "
                >
                  {{ variant.is_active ? 'Active' : 'Inactive' }}
                </span>

                <!-- Effective availability: product && variant && outlet -->
                <span
                  v-if="variant.is_active"
                  data-testid="variant-effective"
                  class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full border text-[10px] font-bold"
                  :class="
                    variant.effectively_available
                      ? 'bg-info/10 text-info border-info/20'
                      : 'bg-warning/10 text-warning border-warning/20'
                  "
                >
                  {{ variant.effectively_available ? 'Sellable' : 'Sold out' }}
                </span>
              </div>
            </td>

            <!-- Actions -->
            <td v-if="canWrite" class="px-6 py-3">
              <div class="flex items-center justify-end gap-1">
                <button
                  v-if="!variant.is_default && variant.is_active"
                  type="button"
                  @click="$emit('move-default', variant)"
                  :aria-label="`Make ${variant.name} the default variant`"
                  class="px-2.5 py-1.5 rounded-lg text-[11px] font-semibold text-text-secondary hover:bg-primary/10 hover:text-primary transition-colors whitespace-nowrap"
                >
                  Set default
                </button>

                <button
                  type="button"
                  @click="$emit('edit', variant)"
                  :aria-label="`Edit ${variant.name}`"
                  class="px-2.5 py-1.5 rounded-lg text-[11px] font-semibold text-text-secondary hover:bg-primary/10 hover:text-primary transition-colors whitespace-nowrap"
                >
                  Edit
                </button>

                <button
                  type="button"
                  @click="$emit('toggle-active', variant)"
                  :aria-label="`${variant.is_active ? 'Deactivate' : 'Activate'} ${variant.name}`"
                  class="px-2.5 py-1.5 rounded-lg text-[11px] font-semibold text-text-secondary hover:bg-warning/10 hover:text-warning transition-colors whitespace-nowrap"
                >
                  {{ variant.is_active ? 'Deactivate' : 'Activate' }}
                </button>

                <button
                  type="button"
                  @click="$emit('delete', variant)"
                  :aria-label="`Delete ${variant.name}`"
                  class="px-2.5 py-1.5 rounded-lg text-[11px] font-semibold text-text-secondary hover:bg-error/10 hover:text-error transition-colors whitespace-nowrap"
                >
                  Delete
                </button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
</template>
