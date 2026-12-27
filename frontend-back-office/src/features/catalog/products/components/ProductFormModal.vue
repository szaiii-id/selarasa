<script setup lang="ts">
import { computed, onBeforeUnmount, ref, useId, watch } from 'vue';
import { useModalFocus } from '@shared/composables/useModalFocus';
import { normalizeMoneyInput } from '@/features/catalog/products/utils/money';
import AffectedVariantsAlert from '@/shared/components/common/AffectedVariantsAlert.vue';
import type { AffectedVariant } from '@/shared/utils/affectedVariants';
import type { ProductCategory } from '@/features/catalog/categories/types/productCategory';
import type {
  Product,
  ProductFormSubmission,
  ProductPayload,
  StockMode,
} from '@/features/catalog/products/types/product';

const props = defineProps<{
  isOpen: boolean;
  isLoading: boolean;
  /** Null creates a product; a row edits it. */
  productToEdit: Product | null;
  /** Whole category list; the form offers active categories only. */
  categoryOptions: ProductCategory[];
  errors: Record<string, string[]>;
  /** Non-field failure, e.g. a 409 conflict from the backend. */
  generalError: string | null;
  /** Variants blocking a stock_mode change (409 affected_variants). */
  affectedVariants?: AffectedVariant[];
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'submit', submission: ProductFormSubmission): void;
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
interface ProductForm {
  category_id: string;
  name: string;
  sku: string;
  stock_mode: StockMode;
  is_taxable: boolean;
  is_service_chargeable: boolean;
  is_active: boolean;
  allow_restock_on_refund: boolean;
  sort_order: number;
  description: string;
  /** Create only: template price of the default variant. */
  default_price: string;
  /** Create only. */
  default_variant_name: string;
  /** Create only. */
  default_variant_sku: string;
}

const emptyForm = (): ProductForm => ({
  category_id: '',
  name: '',
  sku: '',
  stock_mode: 'recipe',
  is_taxable: true,
  is_service_chargeable: true,
  is_active: true,
  allow_restock_on_refund: false,
  sort_order: 0,
  description: '',
  default_price: '',
  default_variant_name: '',
  default_variant_sku: '',
});

const form = ref<ProductForm>(emptyForm());

const isEditing = computed(() => props.productToEdit !== null);
const conflictVariants = computed(() => props.affectedVariants ?? []);

/**
 * The API only accepts live, active categories on create/update. The current
 * category of the edited product stays visible even if it was deactivated
 * afterwards, so the form never silently changes it.
 */
const selectableCategories = computed(() =>
  props.categoryOptions.filter(
    (category) => category.is_active || category.id === props.productToEdit?.category_id,
  ),
);

const normalizedPrice = computed(() => normalizeMoneyInput(form.value.default_price));

const isValid = computed(() => {
  const name = form.value.name.trim();
  const sku = form.value.sku.trim();
  const order = Number(form.value.sort_order);

  return (
    form.value.category_id !== '' &&
    name.length > 0 &&
    name.length <= 150 &&
    sku.length > 0 &&
    sku.length <= 100 &&
    (isEditing.value || normalizedPrice.value !== null) &&
    Number.isInteger(order) &&
    order >= 0
  );
});

// ==========================================
// IMAGE STATE
// ==========================================
const imageFile = ref<File | null>(null);
const imageError = ref<string | null>(null);
const removeImage = ref(false);
const fileInput = ref<HTMLInputElement | null>(null);
const localPreviewUrl = ref<string | null>(null);

const ACCEPTED_IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
const MAX_IMAGE_BYTES = 2 * 1024 * 1024;

const previewUrl = computed<string | null>(() => {
  if (localPreviewUrl.value) return localPreviewUrl.value;
  if (removeImage.value) return null;
  return props.productToEdit?.image_url ?? null;
});

watch(imageFile, (file) => {
  if (localPreviewUrl.value) {
    URL.revokeObjectURL(localPreviewUrl.value);
    localPreviewUrl.value = null;
  }

  // jsdom (tests) has no createObjectURL: the preview is simply skipped.
  if (file && typeof URL.createObjectURL === 'function') {
    localPreviewUrl.value = URL.createObjectURL(file);
  }
});

onBeforeUnmount(() => {
  if (localPreviewUrl.value) URL.revokeObjectURL(localPreviewUrl.value);
});

const onImageSelected = (event: Event) => {
  const input = event.target as HTMLInputElement;
  const file = input.files?.[0];

  if (!file) return;

  if (!ACCEPTED_IMAGE_TYPES.includes(file.type)) {
    imageError.value = 'Use a JPG, PNG or WebP image.';
    input.value = '';
    return;
  }

  if (file.size > MAX_IMAGE_BYTES) {
    imageError.value = 'The image must be 2 MB or smaller.';
    input.value = '';
    return;
  }

  imageError.value = null;
  removeImage.value = false;
  imageFile.value = file;
};

const clearImage = () => {
  if (imageFile.value) {
    imageFile.value = null;
    if (fileInput.value) fileInput.value.value = '';
    return;
  }

  removeImage.value = true;
};

// ==========================================
// LIFECYCLE
// ==========================================
watch(
  () => props.isOpen,
  (isOpen) => {
    if (!isOpen) return;

    const editing = props.productToEdit;
    form.value = editing
      ? {
          category_id: String(editing.category_id),
          name: editing.name,
          sku: editing.sku,
          stock_mode: editing.stock_mode,
          is_taxable: editing.is_taxable,
          is_service_chargeable: editing.is_service_chargeable,
          is_active: editing.is_active,
          allow_restock_on_refund: editing.allow_restock_on_refund ?? false,
          sort_order: editing.sort_order,
          description: editing.description ?? '',
          default_price: '',
          default_variant_name: '',
          default_variant_sku: '',
        }
      : emptyForm();

    imageFile.value = null;
    imageError.value = null;
    removeImage.value = false;
    if (fileInput.value) fileInput.value.value = '';
  },
  { immediate: true },
);

// ==========================================
// HANDLERS
// ==========================================
const handleSubmit = () => {
  if (!isValid.value || props.isLoading) return;

  const payload: ProductPayload = {
    category_id: Number(form.value.category_id),
    name: form.value.name.trim(),
    sku: form.value.sku.trim().toUpperCase(),
    stock_mode: form.value.stock_mode,
    is_taxable: form.value.is_taxable,
    is_service_chargeable: form.value.is_service_chargeable,
    is_active: form.value.is_active,
    allow_restock_on_refund: form.value.allow_restock_on_refund,
    sort_order: Number(form.value.sort_order),
    description: form.value.description.trim() ? form.value.description.trim() : null,
  };

  if (!isEditing.value && normalizedPrice.value !== null) {
    payload.default_price = normalizedPrice.value;

    if (form.value.default_variant_name.trim()) {
      payload.default_variant_name = form.value.default_variant_name.trim();
    }

    if (form.value.default_variant_sku.trim()) {
      payload.default_variant_sku = form.value.default_variant_sku.trim().toUpperCase();
    }
  }

  emit('submit', {
    payload,
    imageFile: imageFile.value,
    removeImage: removeImage.value,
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
          class="w-full max-w-2xl bg-surface rounded-3xl shadow-2xl overflow-hidden outline-none max-h-[90vh] flex flex-col"
        >
          <!-- Header -->
          <div class="px-6 py-5 border-b border-white/60 flex items-center justify-between shrink-0">
            <div>
              <h2 :id="titleId" class="text-lg font-bold">
                {{ isEditing ? 'Edit Product' : 'Add Product' }}
              </h2>
              <p class="text-xs text-text-secondary mt-0.5">
                {{
                  isEditing
                    ? 'Update the product details, photo and flags'
                    : 'Create a product, its default variant and its first price'
                }}
              </p>
            </div>
            <button
              type="button"
              aria-label="Close dialog"
              @click="handleClose"
              class="w-8 h-8 rounded-lg hover:bg-black/5 text-text-secondary flex items-center justify-center focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
            >
              <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
              </svg>
            </button>
          </div>

          <!-- Body -->
          <form class="px-6 py-5 space-y-5 overflow-y-auto overscroll-contain" @submit.prevent="handleSubmit">
            <!-- General error (409 / network) -->
            <div
              v-if="generalError"
              role="alert"
              class="p-3 rounded-xl bg-error/10 border border-error/20 text-xs text-error flex gap-2"
            >
              <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path
                  stroke-linecap="round"
                  stroke-linejoin="round"
                  d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"
                />
              </svg>
              <span>{{ generalError }}</span>
            </div>

            <!-- 409: the stock_mode change would break these variants' recipes -->
            <AffectedVariantsAlert
              v-if="conflictVariants.length > 0"
              :variants="conflictVariants"
              title="Mode stok tidak dapat diubah"
              description="Masih ada varian dengan resep aktif yang memakai mode stok ini. Sesuaikan atau kosongkan resepnya terlebih dahulu."
            />

            <!-- Name + SKU -->
            <div class="grid gap-4 sm:grid-cols-2">
              <div>
                <label for="product-name" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                  Name <span class="text-error">*</span>
                </label>
                <input
                  id="product-name"
                  v-model="form.name"
                  type="text"
                  name="name"
                  autocomplete="off"
                  placeholder="e.g., Nasi Goreng"
                  maxlength="150"
                  :aria-invalid="!!errors.name"
                  :aria-describedby="errors.name ? 'product-name-error' : undefined"
                  class="w-full px-4 py-2.5 rounded-xl bg-white/60 border text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                  :class="errors.name ? 'border-error' : 'border-white/70'"
                />
                <p v-if="errors.name" id="product-name-error" class="mt-1.5 text-[11px] text-error font-medium">
                  {{ errors.name[0] }}
                </p>
              </div>

              <div>
                <label for="product-sku" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                  SKU <span class="text-error">*</span>
                </label>
                <input
                  id="product-sku"
                  v-model="form.sku"
                  type="text"
                  name="sku"
                  autocomplete="off"
                  placeholder="e.g., NASI-01"
                  maxlength="100"
                  :aria-invalid="!!errors.sku"
                  :aria-describedby="errors.sku ? 'product-sku-error' : 'product-sku-hint'"
                  class="w-full px-4 py-2.5 rounded-xl bg-white/60 border text-sm font-mono uppercase outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                  :class="errors.sku ? 'border-error' : 'border-white/70'"
                />
                <p v-if="errors.sku" id="product-sku-error" class="mt-1.5 text-[11px] text-error font-medium">
                  {{ errors.sku[0] }}
                </p>
                <p v-else id="product-sku-hint" class="mt-1.5 text-[10px] text-text-secondary">
                  Stored uppercase; must be unique, even after deletion.
                </p>
              </div>
            </div>

            <!-- Category + stock mode -->
            <div class="grid gap-4 sm:grid-cols-2">
              <div>
                <label for="product-category" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                  Category <span class="text-error">*</span>
                </label>
                <select
                  id="product-category"
                  v-model="form.category_id"
                  name="category_id"
                  :aria-invalid="!!errors.category_id"
                  :aria-describedby="errors.category_id ? 'product-category-error' : 'product-category-hint'"
                  class="w-full px-4 py-2.5 rounded-xl bg-white/60 border text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                  :class="errors.category_id ? 'border-error' : 'border-white/70'"
                >
                  <option value="" disabled>Select a category</option>
                  <option v-for="option in selectableCategories" :key="option.id" :value="String(option.id)">
                    {{ option.parent_id === null ? option.name : `↳ ${option.name}` }}
                  </option>
                </select>
                <p v-if="errors.category_id" id="product-category-error" class="mt-1.5 text-[11px] text-error font-medium">
                  {{ errors.category_id[0] }}
                </p>
                <p v-else id="product-category-hint" class="mt-1.5 text-[10px] text-text-secondary">
                  Only active categories can receive a product.
                </p>
              </div>

              <div>
                <label for="product-stock-mode" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                  Stock mode <span class="text-error">*</span>
                </label>
                <select
                  id="product-stock-mode"
                  v-model="form.stock_mode"
                  name="stock_mode"
                  :aria-invalid="!!errors.stock_mode"
                  :aria-describedby="errors.stock_mode ? 'product-stock-mode-error' : 'product-stock-mode-hint'"
                  class="w-full px-4 py-2.5 rounded-xl bg-white/60 border text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                  :class="errors.stock_mode ? 'border-error' : 'border-white/70'"
                >
                  <option value="recipe">Recipe (deducted from ingredients)</option>
                  <option value="direct">Direct (own stock)</option>
                  <option value="none">None (no stock tracking)</option>
                </select>
                <p v-if="errors.stock_mode" id="product-stock-mode-error" class="mt-1.5 text-[11px] text-error font-medium">
                  {{ errors.stock_mode[0] }}
                </p>
                <p v-else id="product-stock-mode-hint" class="mt-1.5 text-[10px] text-text-secondary">
                  How the product consumes stock.
                </p>
              </div>
            </div>

            <!-- Sort order + flags -->
            <div class="flex flex-wrap items-end gap-4">
              <div class="flex-1 min-w-[140px]">
                <label for="product-sort" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                  Sort order
                </label>
                <input
                  id="product-sort"
                  v-model.number="form.sort_order"
                  type="number"
                  name="sort_order"
                  min="0"
                  step="1"
                  :aria-invalid="!!errors.sort_order"
                  :aria-describedby="errors.sort_order ? 'product-sort-error' : undefined"
                  class="w-full px-4 py-2.5 rounded-xl bg-white/60 border text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                  :class="errors.sort_order ? 'border-error' : 'border-white/70'"
                />
                <p v-if="errors.sort_order" id="product-sort-error" class="mt-1.5 text-[11px] text-error font-medium">
                  {{ errors.sort_order[0] }}
                </p>
              </div>

              <label class="flex items-center gap-2.5 px-4 py-2.5 rounded-xl bg-white/60 border border-white/70 cursor-pointer select-none">
                <input
                  v-model="form.is_taxable"
                  type="checkbox"
                  name="is_taxable"
                  class="w-4 h-4 rounded accent-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
                />
                <span class="text-sm font-semibold">Taxable</span>
              </label>

              <label class="flex items-center gap-2.5 px-4 py-2.5 rounded-xl bg-white/60 border border-white/70 cursor-pointer select-none">
                <input
                  v-model="form.is_service_chargeable"
                  type="checkbox"
                  name="is_service_chargeable"
                  class="w-4 h-4 rounded accent-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
                />
                <span class="text-sm font-semibold">Service charge</span>
              </label>

              <label class="flex items-center gap-2.5 px-4 py-2.5 rounded-xl bg-white/60 border border-white/70 cursor-pointer select-none">
                <input
                  v-model="form.is_active"
                  type="checkbox"
                  name="is_active"
                  class="w-4 h-4 rounded accent-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
                />
                <span class="text-sm font-semibold">Active</span>
              </label>
            </div>

            <label class="flex items-start gap-2.5 px-4 py-3 rounded-xl bg-white/60 border border-white/70 cursor-pointer select-none">
              <input
                v-model="form.allow_restock_on_refund"
                type="checkbox"
                name="allow_restock_on_refund"
                data-testid="product-allow-restock"
                class="mt-0.5 w-4 h-4 rounded accent-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
              />
              <span>
                <span class="block text-sm font-semibold">Boleh Restock Saat Refund</span>
                <span class="block text-[10px] text-text-secondary mt-0.5">
                  Aktifkan hanya untuk produk kemasan tersegel seperti air botol atau snack retail.
                </span>
              </span>
            </label>

            <!-- Description -->
            <div>
              <label for="product-description" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                Description
              </label>
              <textarea
                id="product-description"
                v-model="form.description"
                name="description"
                rows="2"
                placeholder="Short description shown to cashiers…"
                :aria-invalid="!!errors.description"
                :aria-describedby="errors.description ? 'product-description-error' : undefined"
                class="w-full px-4 py-2.5 rounded-xl bg-white/60 border text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30 resize-none"
                :class="errors.description ? 'border-error' : 'border-white/70'"
              ></textarea>
              <p v-if="errors.description" id="product-description-error" class="mt-1.5 text-[11px] text-error font-medium">
                {{ errors.description[0] }}
              </p>
            </div>

            <!-- Create-only: default variant -->
            <fieldset v-if="!isEditing" class="p-4 rounded-2xl bg-primary/5 border border-primary/15 space-y-4">
              <legend class="px-1 text-[10px] font-bold uppercase tracking-widest text-primary">
                Default variant
              </legend>

              <div class="grid gap-4 sm:grid-cols-3">
                <div>
                  <label for="product-default-price" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                    Template price <span class="text-error">*</span>
                  </label>
                  <input
                    id="product-default-price"
                    v-model="form.default_price"
                    type="text"
                    inputmode="decimal"
                    name="default_price"
                    placeholder="e.g., 28000"
                    :aria-invalid="!!errors.default_price"
                    :aria-describedby="errors.default_price ? 'product-default-price-error' : 'product-default-price-hint'"
                    class="w-full px-4 py-2.5 rounded-xl bg-white/60 border text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                    :class="errors.default_price ? 'border-error' : 'border-white/70'"
                  />
                  <p v-if="errors.default_price" id="product-default-price-error" class="mt-1.5 text-[11px] text-error font-medium">
                    {{ errors.default_price[0] }}
                  </p>
                  <p v-else id="product-default-price-hint" class="mt-1.5 text-[10px] text-text-secondary">
                    {{ normalizedPrice ? `Sent as ${normalizedPrice}` : 'Sent as a decimal string, e.g. 28000.00' }}
                  </p>
                </div>

                <div>
                  <label for="product-default-variant-name" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                    Variant name
                  </label>
                  <input
                    id="product-default-variant-name"
                    v-model="form.default_variant_name"
                    type="text"
                    name="default_variant_name"
                    placeholder="Default"
                    maxlength="100"
                    :aria-invalid="!!errors.default_variant_name"
                    class="w-full px-4 py-2.5 rounded-xl bg-white/60 border text-sm outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                    :class="errors.default_variant_name ? 'border-error' : 'border-white/70'"
                  />
                  <p v-if="errors.default_variant_name" class="mt-1.5 text-[11px] text-error font-medium">
                    {{ errors.default_variant_name[0] }}
                  </p>
                </div>

                <div>
                  <label for="product-default-variant-sku" class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                    Variant SKU
                  </label>
                  <input
                    id="product-default-variant-sku"
                    v-model="form.default_variant_sku"
                    type="text"
                    name="default_variant_sku"
                    placeholder="{SKU}-DEFAULT"
                    maxlength="100"
                    :aria-invalid="!!errors.default_variant_sku"
                    class="w-full px-4 py-2.5 rounded-xl bg-white/60 border text-sm font-mono uppercase outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                    :class="errors.default_variant_sku ? 'border-error' : 'border-white/70'"
                  />
                  <p v-if="errors.default_variant_sku" class="mt-1.5 text-[11px] text-error font-medium">
                    {{ errors.default_variant_sku[0] }}
                  </p>
                </div>
              </div>
            </fieldset>

            <!-- Image -->
            <div>
              <p class="block text-[10px] font-bold uppercase tracking-widest text-text-secondary mb-2">
                Product photo
              </p>

              <div class="flex flex-wrap items-center gap-4 p-4 rounded-2xl bg-white/40 border border-white/70">
                <div class="w-20 h-20 rounded-xl overflow-hidden bg-primary/10 text-primary flex items-center justify-center shrink-0">
                  <img v-if="previewUrl" :src="previewUrl" alt="Product photo preview" class="w-full h-full object-cover" />
                  <svg v-else class="w-7 h-7" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 15.75l5.159-5.159a2.25 2.25 0 013.182 0l5.159 5.159m-1.5-1.5l1.409-1.409a2.25 2.25 0 013.182 0l2.909 2.909M18 9h.008v.008H18V9zm-6 9h9a2.25 2.25 0 002.25-2.25V6.75A2.25 2.25 0 0018 4.5H6A2.25 2.25 0 003.75 6.75v10.5A2.25 2.25 0 006 19.5z" />
                  </svg>
                </div>

                <div class="flex-1 min-w-[180px]">
                  <div class="flex flex-wrap items-center gap-2">
                    <label
                      for="product-image-input"
                      class="px-4 py-2 rounded-xl bg-white/70 border border-white/80 text-xs font-bold cursor-pointer hover:bg-white transition focus-within:ring-2 focus-within:ring-primary/40"
                    >
                      Choose image
                    </label>
                    <input
                      id="product-image-input"
                      ref="fileInput"
                      type="file"
                      accept="image/jpeg,image/png,image/webp"
                      class="sr-only"
                      @change="onImageSelected"
                    />

                    <button
                      v-if="imageFile || previewUrl"
                      type="button"
                      @click="clearImage"
                      class="px-4 py-2 rounded-xl text-xs font-bold text-error hover:bg-error/10 transition"
                    >
                      Remove photo
                    </button>
                  </div>

                  <p class="mt-1.5 text-[10px] text-text-secondary">
                    JPG, PNG or WebP, up to 2 MB.
                    <span v-if="!isEditing">Uploaded right after the product is created.</span>
                    <span v-else-if="removeImage">The current photo will be deleted on save.</span>
                  </p>
                  <p v-if="imageError" class="mt-1.5 text-[11px] text-error font-medium" role="alert">
                    {{ imageError }}
                  </p>
                </div>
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
                {{ isEditing ? 'Save changes' : 'Create product' }}
              </button>
            </div>
          </form>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
