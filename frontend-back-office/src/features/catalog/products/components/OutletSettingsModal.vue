<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import { useModalFocus } from '@shared/composables/useModalFocus';
import {
  formatMoneyInput,
  normalizeMoneyInput,
} from '@/features/catalog/products/utils/money';
import type {
  OutletSettingsPayload,
  Product,
  ProductVariant,
} from '@/features/catalog/products/types/product';

const props = defineProps<{
  isOpen: boolean;
  isLoading: boolean;
  /** Variant whose current-outlet row is edited. */
  variant: ProductVariant | null;
  /** Parent product, used for the effective availability formula. */
  product: Product | null;
  errors: Record<string, string[]>;
  generalError: string | null;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'submit', payload: OutletSettingsPayload): void;
}>();

// ==========================================
// A11Y
// ==========================================
const titleId = useId();
const dialogPanel = ref<HTMLElement | null>(null);

useModalFocus(dialogPanel, () => props.isOpen, {
  canClose: () => !props.isLoading,
  onClose: () => emit('close'),
});

// ==========================================
// FORM STATE
// ==========================================
interface OutletForm {
  /** Displayed the id-ID way; normalized to a plain decimal on submit. */
  price: string;
  is_available: boolean;
  unavailable_reason: string;
}

const emptyForm = (): OutletForm => ({
  price: '',
  is_available: true,
  unavailable_reason: '',
});

const form = ref<OutletForm>(emptyForm());

/** Current outlet row, or null when the variant is unassigned here. */
const outletSettings = computed(() => props.variant?.outlet_settings[0] ?? null);
const isAssigned = computed(() => outletSettings.value !== null);

const normalizedPrice = computed(() => normalizeMoneyInput(form.value.price));
const priceIsInvalid = computed(() => normalizedPrice.value === null);
const reasonTooLong = computed(
  () => !form.value.is_available && form.value.unavailable_reason.length > 255,
);

const isValid = computed(() => !priceIsInvalid.value && !reasonTooLong.value);

/**
 * Same formula as the backend: the product, the variant and this outlet's
 * availability must all be on. Computed from the live form so the toggle
 * updates the preview before saving.
 */
const effectivelyAvailable = computed(
  () =>
    Boolean(props.product?.is_active) &&
    Boolean(props.variant?.is_active) &&
    form.value.is_available,
);

const blockers = computed<string[]>(() => {
  const reasons: string[] = [];
  if (!props.product?.is_active) reasons.push('the product is inactive');
  if (!props.variant?.is_active) reasons.push('the variant is inactive');
  if (!form.value.is_available) reasons.push('it is marked unavailable at this outlet');
  return reasons;
});

// An available item cannot carry a reason for being unavailable.
watch(
  () => form.value.is_available,
  (isAvailable) => {
    if (isAvailable) form.value.unavailable_reason = '';
  },
);

watch(
  () => props.isOpen,
  (isOpen) => {
    if (!isOpen) return;

    const settings = props.variant?.outlet_settings[0] ?? null;

    // Unassigned: start empty. Never seed the price from default_price.
    form.value = settings
      ? {
          price: formatMoneyInput(settings.price),
          is_available: settings.is_available,
          unavailable_reason: settings.unavailable_reason ?? '',
        }
      : emptyForm();
  },
  { immediate: true },
);

// ==========================================
// HANDLERS
// ==========================================
const handleSubmit = () => {
  if (!isValid.value || props.isLoading || normalizedPrice.value === null) return;

  emit('submit', {
    price: normalizedPrice.value,
    is_available: form.value.is_available,
    unavailable_reason: form.value.is_available
      ? null
      : form.value.unavailable_reason.trim() || null,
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
          class="w-full max-w-lg bg-surface rounded-3xl shadow-2xl overflow-hidden outline-none max-h-[90vh] flex flex-col"
        >
          <!-- Header -->
          <div class="px-6 py-5 border-b border-white/60 flex items-center justify-between shrink-0 gap-3">
            <div class="min-w-0">
              <h2 :id="titleId" class="text-lg font-bold">Outlet settings</h2>
              <p class="text-xs text-text-secondary mt-0.5 truncate">
                {{ variant?.name }} · {{ variant?.sku }} - price and availability for the current outlet
              </p>
            </div>
            <button
              type="button"
              aria-label="Close dialog"
              @click="handleClose"
              class="w-8 h-8 shrink-0 rounded-lg hover:bg-black/5 text-text-secondary flex items-center justify-center focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
            >
              <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
              </svg>
            </button>
          </div>

          <!-- Body -->
          <form class="px-6 py-5 space-y-5 overflow-y-auto overscroll-contain" @submit.prevent="handleSubmit">
            <div
              v-if="generalError"
              role="alert"
              class="p-3 rounded-xl bg-error/10 border border-error/20 text-xs text-error flex gap-2"
            >
              <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
              </svg>
              <span>{{ generalError }}</span>
            </div>

            <!-- Unassigned state: no fallback to the template price -->
            <div
              v-if="!isAssigned"
              class="p-3 rounded-xl bg-info/5 border border-info/20 text-xs text-info flex gap-2"
            >
              <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
              </svg>
              <span>
                This variant has no price at this outlet yet. Saving assigns it to the current
                outlet; the template price is never used as a fallback.
              </span>
            </div>

            <!-- Price -->
            <div>
              <label for="outlet-price" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                Outlet price <span class="text-error">*</span>
              </label>
              <input
                id="outlet-price"
                v-model="form.price"
                type="text"
                inputmode="decimal"
                name="price"
                autocomplete="off"
                placeholder="e.g., 28.000"
                :aria-invalid="(priceIsInvalid && form.price.trim() !== '') || !!errors.price"
                :aria-describedby="
                  errors.price || (priceIsInvalid && form.price.trim() !== '')
                    ? 'outlet-price-error'
                    : 'outlet-price-hint'
                "
                class="w-full px-4 py-2.5 rounded-xl bg-white/60 border text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                :class="
                  errors.price || (priceIsInvalid && form.price.trim() !== '')
                    ? 'border-error'
                    : 'border-white/70'
                "
              />
              <p v-if="errors.price" id="outlet-price-error" class="mt-1.5 text-[11px] text-error font-medium">
                {{ errors.price[0] }}
              </p>
              <p
                v-else-if="priceIsInvalid && form.price.trim() !== ''"
                id="outlet-price-error"
                class="mt-1.5 text-[11px] text-error font-medium"
              >
                Enter an amount with at most two decimals.
              </p>
              <p v-else id="outlet-price-hint" class="mt-1.5 text-[10px] text-text-secondary">
                {{
                  normalizedPrice
                    ? `Sent as ${normalizedPrice}`
                    : 'Shown in id-ID format; sent as a plain decimal string, e.g. 28000.00'
                }}
              </p>
            </div>

            <!-- Availability -->
            <label
              for="outlet-available"
              class="flex items-start justify-between gap-4 px-4 py-3 rounded-2xl bg-white/60 border border-white/70 cursor-pointer select-none"
            >
              <span class="min-w-0">
                <span class="block text-sm font-semibold">Available at this outlet</span>
                <span class="block text-[10px] text-text-secondary mt-0.5">
                  Off marks this variant as sold out for the current outlet only.
                </span>
              </span>
              <input
                id="outlet-available"
                v-model="form.is_available"
                type="checkbox"
                name="is_available"
                class="mt-0.5 w-4 h-4 shrink-0 rounded accent-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
              />
            </label>

            <!-- Unavailable reason -->
            <div>
              <label for="outlet-reason" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                Unavailable reason
              </label>
              <input
                id="outlet-reason"
                v-model="form.unavailable_reason"
                type="text"
                name="unavailable_reason"
                autocomplete="off"
                maxlength="255"
                :disabled="form.is_available"
                placeholder="e.g., Out of stock"
                :aria-invalid="!!errors.unavailable_reason"
                :aria-describedby="
                  errors.unavailable_reason ? 'outlet-reason-error' : 'outlet-reason-hint'
                "
                class="w-full px-4 py-2.5 rounded-xl bg-white/60 border text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30 disabled:opacity-50 disabled:cursor-not-allowed"
                :class="errors.unavailable_reason ? 'border-error' : 'border-white/70'"
              />
              <p v-if="errors.unavailable_reason" id="outlet-reason-error" class="mt-1.5 text-[11px] text-error font-medium">
                {{ errors.unavailable_reason[0] }}
              </p>
              <p v-else-if="form.is_available" id="outlet-reason-hint" class="mt-1.5 text-[10px] text-text-secondary">
                Cleared and disabled while the variant is available.
              </p>
              <p v-else id="outlet-reason-hint" class="mt-1.5 text-[10px] text-text-secondary">
                Shown to the team when the item is sold out. {{ form.unavailable_reason.length }}/255
              </p>
            </div>

            <!-- Effective availability -->
            <div
              role="status"
              aria-live="polite"
              class="rounded-2xl border p-4 flex gap-3 text-xs"
              :class="
                effectivelyAvailable
                  ? 'bg-success/5 border-success/20 text-success'
                  : 'bg-warning/5 border-warning/20 text-warning'
              "
            >
              <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path
                  v-if="effectivelyAvailable"
                  stroke-linecap="round"
                  stroke-linejoin="round"
                  d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"
                />
                <path
                  v-else
                  stroke-linecap="round"
                  stroke-linejoin="round"
                  d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"
                />
              </svg>
              <div class="min-w-0">
                <p class="font-bold">
                  {{ effectivelyAvailable ? 'Sellable at this outlet' : 'Not sellable at this outlet' }}
                </p>
                <p class="mt-0.5 opacity-90">
                  {{
                    effectivelyAvailable
                      ? 'The product, the variant and this outlet are all available.'
                      : `Because ${blockers.join(', ')}.`
                  }}
                </p>
              </div>
            </div>

            <!-- Footer -->
            <div class="pt-4 border-t border-white/60 flex justify-end gap-3">
              <button
                type="button"
                @click="handleClose"
                :disabled="isLoading"
                class="px-5 py-2.5 rounded-xl border border-custom-border text-sm font-semibold hover:bg-white/60 transition disabled:opacity-50"
              >
                Cancel
              </button>
              <button
                type="submit"
                :disabled="isLoading || !isValid"
                class="px-5 py-2.5 rounded-xl bg-primary text-white text-sm font-bold shadow hover:opacity-90 transition disabled:opacity-50 disabled:cursor-not-allowed flex items-center gap-2"
              >
                <svg v-if="isLoading" class="w-3.5 h-3.5 animate-spin" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                  <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                  <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z" />
                </svg>
                {{ isAssigned ? 'Save settings' : 'Assign to outlet' }}
              </button>
            </div>
          </form>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
