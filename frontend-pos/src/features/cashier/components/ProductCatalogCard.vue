<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { formatRupiah, toMinorUnits } from '@shared/utils/money';
import type { PosCatalogProduct, PosCatalogVariant } from '@shared/types/posCatalog';

const props = defineProps<{
  product: PosCatalogProduct;
  variant: PosCatalogVariant;
  locked?: boolean;
}>();

const emit = defineEmits<{
  (e: 'select', product: PosCatalogProduct, variant: PosCatalogVariant): void;
}>();

const imageError = ref(false);

watch(
  () => props.product.image_url,
  () => {
    imageError.value = false;
  },
);

const hasImage = computed(() => Boolean(props.product.image_url) && !imageError.value);

const initials = computed(() => {
  const words = props.product.name.trim().split(/\s+/).filter(Boolean);

  if (words.length === 0) return '?';
  if (words.length === 1) return (words[0] ?? '').slice(0, 2).toUpperCase();

  return `${(words[0] ?? '').charAt(0)}${(words[1] ?? '').charAt(0)}`.toUpperCase();
});

const status = computed<'sold-out' | 'modifier-unavailable' | null>(() => {
  if (props.variant.status === 'outlet_sold_out') return 'sold-out';
  if (!props.variant.is_orderable) return 'modifier-unavailable';

  return null;
});

const isDisabled = computed(
  () =>
    Boolean(props.locked) ||
    props.variant.status !== 'available' ||
    !props.variant.is_orderable,
);

const select = (): void => {
  if (isDisabled.value) return;
  emit('select', props.product, props.variant);
};
</script>

<template>
  <button
    type="button"
    data-testid="product-card"
    class="group flex flex-col overflow-hidden rounded-xl border border-custom-border bg-white/60 text-left transition hover:border-primary/50 disabled:cursor-not-allowed disabled:opacity-60"
    :disabled="isDisabled"
    @click="select"
  >
    <div
      data-testid="product-image-frame"
      class="relative aspect-[4/3] w-full shrink-0 overflow-hidden bg-primary/10"
    >
      <img
        v-if="hasImage && product.image_url"
        :src="product.image_url"
        :alt="product.name"
        loading="lazy"
        decoding="async"
        data-testid="product-image"
        class="h-full w-full object-cover transition-transform duration-200 group-hover:scale-[1.02]"
        @error="imageError = true"
      />
      <div
        v-else
        data-testid="product-image-fallback"
        aria-hidden="true"
        class="flex h-full w-full flex-col items-center justify-center gap-1 bg-gradient-to-br from-[#f7e8dc] via-[#f0d9c6] to-[#e6c3ab] text-primary"
      >
        <svg class="h-7 w-7 opacity-75" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
          <path
            stroke-linecap="round"
            stroke-linejoin="round"
            d="M5 4v7a3 3 0 0 0 3 3v6m0-16v6m3-6v6m0-6v16M15 4c2 0 3 1.5 3 3.5S17 11 16 12v8"
          />
        </svg>
        <span class="text-lg font-black tracking-tight">{{ initials }}</span>
        <span
          v-if="product.category"
          class="max-w-[85%] truncate text-[9px] font-semibold uppercase tracking-wider text-text-secondary"
        >
          {{ product.category.name }}
        </span>
      </div>
    </div>

    <div class="flex flex-1 flex-col p-2">
      <p class="line-clamp-2 text-xs font-bold leading-tight text-text-primary">
        {{ product.name }}
      </p>
      <p class="mt-0.5 truncate text-[10px] leading-tight text-text-secondary">
        {{ variant.name }} · {{ variant.sku }}
      </p>

      <div class="mt-auto flex items-end justify-between gap-2 pt-1.5">
        <p class="text-sm font-bold leading-none tabular-nums text-primary">
          {{ formatRupiah(toMinorUnits(variant.price)) }}
        </p>
        <span
          v-if="status === 'sold-out'"
          class="shrink-0 rounded-full bg-black/5 px-2 py-0.5 text-[9px] font-bold uppercase text-text-secondary"
        >
          Sold out
        </span>
        <span
          v-else-if="status === 'modifier-unavailable'"
          class="shrink-0 rounded-full bg-warning/15 px-2 py-0.5 text-[9px] font-bold uppercase text-warning"
        >
          Modifier unavailable
        </span>
      </div>
    </div>
  </button>
</template>
