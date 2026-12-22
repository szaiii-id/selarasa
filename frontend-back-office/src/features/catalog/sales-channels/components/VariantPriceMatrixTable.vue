<script setup lang="ts">
import type { VariantRowState } from '../stores/channelPriceStore';

defineProps<{
  rows: VariantRowState[];
  isLoading: boolean;
  errorMessage: string | null;
  canEdit: boolean;
}>();

const emit = defineEmits<{
  (e: 'retry'): void;
  (e: 'save-price', variantId: number): void;
  (e: 'update-draft', variantId: number, value: string): void;
  (e: 'toggle-availability', variantId: number, available: boolean): void;
}>();

const statusLabel = (status: string): string =>
  ({
    available: 'Available',
    channel_price_missing: 'No channel price',
    unavailable: 'Unavailable',
    outlet_not_assigned: 'Not assigned',
  })[status] ?? status;

const onAvailabilityChange = (event: Event, state: VariantRowState): void => {
  const input = event.target as HTMLInputElement;

  emit('toggle-availability', state.row.product_variant_id, input.checked);

  // The row is patched only when the request succeeds; keep the native
  // checkbox in sync with the model instead of showing an optimistic lie.
  input.checked = state.row.channel_available === true;
};

const statusClass = (status: string): string =>
  ({
    available: 'bg-success/10 text-success',
    channel_price_missing: 'bg-warning/10 text-warning',
    unavailable: 'bg-black/5 text-text-secondary',
    outlet_not_assigned: 'bg-error/10 text-error',
  })[status] ?? 'bg-black/5 text-text-secondary';
</script>

<template>
  <div class="flex-1">
    <div v-if="isLoading" class="flex items-center justify-center py-16 text-sm text-text-secondary">
      Loading channel prices...
    </div>

    <div v-else-if="errorMessage" role="alert" class="p-6 text-sm text-error flex flex-col items-center gap-3">
      <span>{{ errorMessage }}</span>
      <button
        type="button"
        class="px-4 py-2 rounded-xl border border-error/30 text-xs font-semibold hover:bg-error/5"
        @click="emit('retry')"
      >
        Try again
      </button>
    </div>

    <div v-else-if="rows.length === 0" class="py-16 text-center">
      <p class="text-sm font-semibold">No variants to price</p>
      <p class="text-xs text-text-secondary mt-1">Assign variants to this outlet first.</p>
    </div>

    <div v-else class="overflow-x-auto">
      <table class="w-full text-left text-sm">
        <caption class="sr-only">Variant prices on this channel</caption>
        <thead class="text-[10px] uppercase tracking-widest text-text-secondary border-b border-white/60">
          <tr>
            <th scope="col" class="px-5 py-3 font-bold">Item</th>
            <th scope="col" class="px-5 py-3 font-bold">Outlet</th>
            <th scope="col" class="px-5 py-3 font-bold">Channel price</th>
            <th scope="col" class="px-5 py-3 font-bold">Status</th>
            <th scope="col" class="px-5 py-3 font-bold">Available</th>
            <th scope="col" class="px-5 py-3 font-bold text-right">Actions</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="state in rows"
            :key="state.row.product_variant_id"
            class="border-b border-white/40 last:border-0 align-top hover:bg-white/30 transition"
          >
            <td class="px-5 py-4">
              <p class="font-semibold">{{ state.row.variant_name }}</p>
              <p class="text-[10px] text-text-secondary">
                {{ state.row.product_name ?? '—' }} · {{ state.row.sku }}
              </p>
            </td>
            <td class="px-5 py-4 text-xs tabular-nums">
              {{ state.row.outlet_price }}
              <p v-if="!state.row.outlet_available" class="text-[10px] text-error">
                {{ state.row.outlet_unavailable_reason ?? 'Unavailable' }}
              </p>
            </td>
            <td class="px-5 py-4">
              <input
                :value="state.draftPrice"
                type="text"
                inputmode="decimal"
                :placeholder="state.row.outlet_price"
                :disabled="!canEdit || state.saving"
                class="w-32 rounded-lg border border-custom-border bg-white/60 px-2 py-1.5 text-xs tabular-nums disabled:opacity-60"
                :aria-label="`Channel price of ${state.row.variant_name}`"
                @input="emit('update-draft', state.row.product_variant_id, ($event.target as HTMLInputElement).value)"
              />
              <p class="text-[10px] text-text-secondary mt-1 font-mono">
                v{{ state.row.channel_price_version ?? '–' }}
              </p>
              <p v-if="state.error" class="text-[10px] text-error mt-1">{{ state.error }}</p>
            </td>
            <td class="px-5 py-4">
              <span
                class="inline-flex items-center px-2.5 py-1 rounded-full text-[10px] font-bold uppercase tracking-wide"
                :class="statusClass(state.row.status)"
              >
                {{ statusLabel(state.row.status) }}
              </span>
            </td>
            <td class="px-5 py-4">
              <input
                type="checkbox"
                class="rounded border-custom-border"
                :checked="state.row.channel_available === true"
                :disabled="!canEdit || state.saving || state.row.channel_price_version === null"
                :title="state.row.channel_price_version === null ? 'Set a channel price first' : undefined"
                :aria-label="`Available on channel for ${state.row.variant_name}`"
                @change="onAvailabilityChange($event, state)"
              />
            </td>
            <td class="px-5 py-4 text-right">
              <button
                v-if="state.conflict"
                type="button"
                class="px-3 py-1.5 rounded-lg border border-warning/40 text-warning text-xs font-semibold hover:bg-warning/5"
                @click="emit('retry')"
              >
                Reload
              </button>
              <button
                v-else
                type="button"
                class="px-3 py-1.5 rounded-lg border border-custom-border text-xs font-semibold hover:bg-white/60 disabled:opacity-40"
                :disabled="!canEdit || state.saving || state.draftPrice.trim() === ''"
                @click="emit('save-price', state.row.product_variant_id)"
              >
                {{ state.saving ? 'Saving...' : 'Save' }}
              </button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>
