<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { storeToRefs } from 'pinia';
import { useProductStore } from '@/features/catalog/products/stores/productStore';
import { useProductVariantStore } from '@/features/catalog/products/stores/productVariantStore';
import { useProductCategoryStore } from '@/features/catalog/categories/stores/productCategoryStore';
import { useAuthStore } from '@/shared/stores/authStore';
import { useTableFilters } from '@/shared/composables/useTableFilters';
import { useModal } from '@/shared/composables/useModal';
import type { AffectedVariant } from '@/shared/utils/affectedVariants';
import type {
  OutletSettingsPayload,
  Product,
  ProductFilterState,
  ProductFormSubmission,
  ProductVariant,
  StockMode,
  VariantPayload,
} from '@/features/catalog/products/types/product';

// ==========================================
// COMPONENTS
// ==========================================
import ProductPageHeader from '@/features/catalog/products/components/ProductPageHeader.vue';
import ProductFilterBar from '@/features/catalog/products/components/ProductFilterBar.vue';
import ProductTable from '@/features/catalog/products/components/ProductTable.vue';
import ProductPagination from '@/features/catalog/products/components/ProductPagination.vue';
import ProductFormModal from '@/features/catalog/products/components/ProductFormModal.vue';
import VariantPanel from '@/features/catalog/products/components/VariantPanel.vue';
import VariantFormModal from '@/features/catalog/products/components/VariantFormModal.vue';
import OutletSettingsModal from '@/features/catalog/products/components/OutletSettingsModal.vue';
import ConfirmModal from '@shared/components/ConfirmModal.vue';
import SuccessModal from '@/shared/components/common/SuccessModal.vue';

// ==========================================
// STORES
// ==========================================
const productStore = useProductStore();
const variantStore = useProductVariantStore();
const categoryStore = useProductCategoryStore();
const authStore = useAuthStore();

const {
  products,
  isLoading: isProductLoading,
  errorMessage: productErrorMessage,
  validationErrors: productValidationErrors,
  pagination,
} = storeToRefs(productStore);

const {
  variants,
  isLoading: isVariantLoading,
  errorMessage: variantErrorMessage,
  validationErrors: variantValidationErrors,
} = storeToRefs(variantStore);

const { allCategories } = storeToRefs(categoryStore);

/**
 * Inventory may read the catalog but never write (the backend also answers
 * 403, the UI simply does not offer the action).
 */
const canWrite = computed(() =>
  ['admin', 'manager'].includes(authStore.user?.role ?? ''),
);

// ==========================================
// FILTERS (URL-synced)
// ==========================================
const loadProducts = () => {
  productStore.fetchProducts({
    search: filters.search || undefined,
    category_id: filters.category_id ? Number(filters.category_id) : undefined,
    stock_mode: (filters.stock_mode || undefined) as StockMode | undefined,
    is_active: filters.is_active === '' ? undefined : filters.is_active === 'true',
    is_available: filters.is_available === '' ? undefined : filters.is_available === 'true',
    page: filters.page,
    per_page: pagination.value.per_page,
  });
};

const loadCategories = () => categoryStore.fetchAllCategories();

const { filters, applyFilters, changePage } = useTableFilters<ProductFilterState>(
  {
    search: '',
    category_id: '',
    stock_mode: '',
    is_active: '',
    is_available: '',
    page: 1,
  },
  loadProducts,
);

watch(
  () => filters.search,
  () => applyFilters(),
);

watch(
  () => [filters.category_id, filters.stock_mode, filters.is_active, filters.is_available],
  () => applyFilters(),
);

// ==========================================
// MODALS
// ==========================================
const formModal = useModal<Product | null>(null);
const confirmModal = useModal<Product | null>(null);
const successModal = useModal({ title: '', message: '' });
const variantFormModal = useModal<ProductVariant | null>(null);
const variantConfirmModal = useModal<ProductVariant | null>(null);
const outletSettingsModal = useModal<ProductVariant | null>(null);

/** Last 409 message, kept outside the modal so it survives its close. */
const conflictMessage = ref<string | null>(null);
const variantConflictMessage = ref<string | null>(null);
/** General (non-field) failures shown inside the form modals. */
const formError = ref<string | null>(null);
/** Variants behind a 409 stock_mode conflict, shown inside the product form. */
const formAffectedVariants = ref<AffectedVariant[]>([]);
const variantFormError = ref<string | null>(null);
const outletSettingsError = ref<string | null>(null);

/** Product whose variant panel is open below the table. */
const selectedProduct = ref<Product | null>(null);

// Any list reload also refreshes the open variant panel's product, so its
// flags and effective availability never stay stale after an edit.
watch(products, (rows) => {
  const selected = selectedProduct.value;
  if (!selected) return;

  const fresh = rows.find((product) => product.id === selected.id);
  if (fresh) selectedProduct.value = fresh;
});

const confirmMessage = computed(() => {
  const name = confirmModal.data.value?.name ?? 'this product';
  return `Delete "${name}"? Its variants are kept but hidden, and this cannot be undone from the catalog.`;
});

const variantConfirmMessage = computed(() => {
  const name = variantConfirmModal.data.value?.name ?? 'this variant';
  return `Delete variant "${name}"? The default variant and the last active variant cannot be deleted.`;
});

// ==========================================
// PAGINATION
// ==========================================
const prevPage = () => {
  if (pagination.value.current_page > 1) {
    changePage(pagination.value.current_page - 1);
  }
};

const nextPage = () => {
  if (pagination.value.current_page < pagination.value.last_page) {
    changePage(pagination.value.current_page + 1);
  }
};

// ==========================================
// PRODUCT ACTIONS
// ==========================================
const openCreate = () => {
  productStore.clearErrors();
  formError.value = null;
  formAffectedVariants.value = [];
  formModal.open(null);
};

const openEdit = (product: Product) => {
  productStore.clearErrors();
  formError.value = null;
  formAffectedVariants.value = [];
  formModal.open(product);
};

const handleProductSubmit = async (submission: ProductFormSubmission) => {
  formError.value = null;
  formAffectedVariants.value = [];
  const editing = formModal.data.value;

  const result = await productStore.saveProduct(
    editing ? editing.id : null,
    submission.payload,
    { file: submission.imageFile, remove: submission.removeImage },
  );

  if (!result.ok) {
    // 422 stays on the field errors; anything else (409, network) is general.
    if (productStore.errorStatus !== null && productStore.errorStatus !== 422) {
      formError.value = productStore.errorMessage;
      // Keep the affected variants visible before the store is cleared.
      formAffectedVariants.value = productStore.affectedVariants;
      // Keep the list free of a form-level failure.
      productStore.clearErrors();
    }
    return;
  }

  formModal.close();
  successModal.open({
    title: editing ? 'Product updated' : 'Product created',
    message: result.imageError
      ? `"${submission.payload.name}" was saved, but the photo could not be uploaded: ${result.imageError}`
      : `Product "${submission.payload.name}" has been ${editing ? 'updated' : 'created'} successfully.`,
  });

  loadProducts();

  if (editing && selectedProduct.value?.id === editing.id) {
    variantStore.fetchVariants(editing.id);
  }
};

const askDelete = (product: Product) => {
  conflictMessage.value = null;
  confirmModal.open(product);
};

const executeDelete = async () => {
  const product = confirmModal.data.value;
  if (!product) return;

  const success = await productStore.deleteProduct(product.id);
  confirmModal.close();

  if (success) {
    successModal.open({
      title: 'Product deleted',
      message: `"${product.name}" has been removed from the catalog.`,
    });
    loadProducts();

    if (selectedProduct.value?.id === product.id) {
      selectedProduct.value = null;
    }
    return;
  }

  if (productStore.errorStatus === 409) {
    conflictMessage.value = productStore.errorMessage;
    productStore.clearErrors();
  }
};

// ==========================================
// VARIANT ACTIONS
// ==========================================
const openVariants = (product: Product) => {
  selectedProduct.value = product;
  variantConflictMessage.value = null;
  variantStore.clearErrors();
  variantStore.clearVariants();
  variantStore.fetchVariants(product.id);
};

const closeVariants = () => {
  selectedProduct.value = null;
  variantConflictMessage.value = null;
  variantStore.clearErrors();
  variantStore.clearVariants();
};

const refreshVariants = () => {
  if (selectedProduct.value) {
    variantStore.fetchVariants(selectedProduct.value.id);
  }
};

const openVariantCreate = () => {
  variantStore.clearErrors();
  variantFormError.value = null;
  variantFormModal.open(null);
};

const openVariantEdit = (variant: ProductVariant) => {
  variantStore.clearErrors();
  variantFormError.value = null;
  variantFormModal.open(variant);
};

const handleVariantSubmit = async (payload: VariantPayload) => {
  const product = selectedProduct.value;
  if (!product) return;

  variantFormError.value = null;
  const editing = variantFormModal.data.value;

  const success = editing
    ? await variantStore.updateVariant(product.id, editing.id, payload)
    : await variantStore.createVariant(product.id, payload);

  if (success) {
    variantFormModal.close();
    successModal.open({
      title: editing ? 'Variant updated' : 'Variant created',
      message: `Variant "${payload.name}" has been ${editing ? 'updated' : 'created'}.`,
    });
    refreshVariants();
    loadProducts();
    return;
  }

  // 422 stays on the field errors; anything else (409, network) is general.
  if (variantStore.errorStatus !== null && variantStore.errorStatus !== 422) {
    variantFormError.value = variantStore.errorMessage;
    variantStore.clearErrors();
  }
};

const moveVariantDefault = async (variant: ProductVariant) => {
  const product = selectedProduct.value;
  if (!product) return;

  variantConflictMessage.value = null;
  const success = await variantStore.updateVariant(product.id, variant.id, {
    is_default: true,
  });

  if (success) {
    successModal.open({
      title: 'Default variant moved',
      message: `"${variant.name}" is now the default variant.`,
    });
    refreshVariants();
    loadProducts();
    return;
  }

  if (variantStore.errorStatus === 409) {
    variantConflictMessage.value = variantStore.errorMessage;
    variantStore.clearErrors();
  }
};

const toggleVariantActive = async (variant: ProductVariant) => {
  const product = selectedProduct.value;
  if (!product) return;

  variantConflictMessage.value = null;
  const success = await variantStore.updateVariant(product.id, variant.id, {
    is_active: !variant.is_active,
  });

  if (success) {
    refreshVariants();
    loadProducts();
    return;
  }

  if (variantStore.errorStatus === 409) {
    variantConflictMessage.value = variantStore.errorMessage;
    variantStore.clearErrors();
  }
};

const askVariantDelete = (variant: ProductVariant) => {
  variantConflictMessage.value = null;
  variantConfirmModal.open(variant);
};

const executeVariantDelete = async () => {
  const product = selectedProduct.value;
  const variant = variantConfirmModal.data.value;
  if (!product || !variant) return;

  const success = await variantStore.deleteVariant(product.id, variant.id);
  variantConfirmModal.close();

  if (success) {
    successModal.open({
      title: 'Variant deleted',
      message: `Variant "${variant.name}" has been deleted.`,
    });
    refreshVariants();
    loadProducts();
    return;
  }

  if (variantStore.errorStatus === 409) {
    variantConflictMessage.value = variantStore.errorMessage;
    variantStore.clearErrors();
  }
};

// ==========================================
// OUTLET SETTINGS (price & availability)
// ==========================================
const openOutletSettings = (variant: ProductVariant) => {
  variantStore.clearErrors();
  outletSettingsError.value = null;
  outletSettingsModal.open(variant);
};

const handleOutletSettingsSubmit = async (payload: OutletSettingsPayload) => {
  const variant = outletSettingsModal.data.value;
  if (!variant) return;

  outletSettingsError.value = null;
  const success = await variantStore.updateOutletSettings(variant.id, payload);

  if (success) {
    outletSettingsModal.close();
    successModal.open({
      title: 'Outlet settings saved',
      message: `Price and availability for "${variant.name}" have been updated at this outlet.`,
    });
    refreshVariants();
    loadProducts();
    return;
  }

  // 422 stays on the field errors; anything else (403, network) is general.
  if (variantStore.errorStatus !== null && variantStore.errorStatus !== 422) {
    outletSettingsError.value = variantStore.errorMessage;
    variantStore.clearErrors();
  }
};

// ==========================================
// LIFECYCLE
// ==========================================
onMounted(() => {
  loadProducts();
  loadCategories();
});
</script>

<template>
  <div class="flex flex-col gap-6 pb-12">

    <ProductPageHeader :can-write="canWrite" @add="openCreate" />

    <!-- Read-only notice (inventory) -->
    <div
      v-if="!canWrite"
      class="p-4 rounded-2xl bg-info/5 border border-info/20 text-xs text-info flex gap-3"
    >
      <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
      </svg>
      <div>
        <strong class="block mb-0.5">Inventory access is read-only.</strong>
        You can browse the menu products and their variants, but prices and catalog changes
        are limited to admins and managers.
      </div>
    </div>

    <!-- Product delete conflict (409) -->
    <div
      v-if="conflictMessage"
      role="alert"
      class="p-4 rounded-2xl bg-error/10 border border-error/20 text-xs text-error flex gap-3 items-start"
    >
      <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
      </svg>
      <div class="flex-1">
        <strong class="block mb-0.5">Cannot delete this product.</strong>
        {{ conflictMessage }}
      </div>
      <button
        type="button"
        aria-label="Dismiss conflict message"
        class="shrink-0 p-1 rounded-lg hover:bg-error/10 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-error/40"
        @click="conflictMessage = null"
      >
        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
        </svg>
      </button>
    </div>

    <ProductFilterBar
      v-model:search="filters.search"
      v-model:category-id="filters.category_id"
      v-model:stock-mode="filters.stock_mode"
      v-model:is-active="filters.is_active"
      v-model:is-available="filters.is_available"
      :category-options="allCategories"
    />

    <div class="bg-surface/40 backdrop-blur-xl border border-white/60 rounded-3xl shadow-sm flex flex-col relative min-h-[300px] overflow-hidden">
      <ProductTable
        :products="products"
        :is-loading="isProductLoading"
        :error-message="productErrorMessage"
        :can-write="canWrite"
        @variants="openVariants"
        @edit="openEdit"
        @delete="askDelete"
        @retry="loadProducts"
      />

      <ProductPagination
        :current-page="pagination.current_page"
        :last-page="pagination.last_page"
        :total="pagination.total"
        @prev="prevPage"
        @next="nextPage"
      />
    </div>

    <!-- Variant panel (below the list, keeps the table context visible) -->
    <VariantPanel
      v-if="selectedProduct"
      :product="selectedProduct"
      :variants="variants"
      :is-loading="isVariantLoading"
      :error-message="variantErrorMessage"
      :conflict-message="variantConflictMessage"
      :can-write="canWrite"
      @close="closeVariants"
      @add="openVariantCreate"
      @edit="openVariantEdit"
      @move-default="moveVariantDefault"
      @toggle-active="toggleVariantActive"
      @outlet-settings="openOutletSettings"
      @delete="askVariantDelete"
      @retry="refreshVariants"
      @dismiss-conflict="variantConflictMessage = null"
    />

    <ProductFormModal
      :is-open="formModal.isOpen.value"
      :is-loading="isProductLoading"
      :product-to-edit="formModal.data.value"
      :category-options="allCategories"
      :errors="productValidationErrors"
      :general-error="formError"
      :affected-variants="formAffectedVariants"
      @close="formModal.close()"
      @submit="handleProductSubmit"
    />

    <VariantFormModal
      :is-open="variantFormModal.isOpen.value"
      :is-loading="isVariantLoading"
      :variant-to-edit="variantFormModal.data.value"
      :can-write="canWrite"
      :errors="variantValidationErrors"
      :general-error="variantFormError"
      @close="variantFormModal.close()"
      @submit="handleVariantSubmit"
    />

    <OutletSettingsModal
      :is-open="outletSettingsModal.isOpen.value"
      :is-loading="isVariantLoading"
      :variant="outletSettingsModal.data.value"
      :product="selectedProduct"
      :errors="variantValidationErrors"
      :general-error="outletSettingsError"
      @close="outletSettingsModal.close()"
      @submit="handleOutletSettingsSubmit"
    />

    <ConfirmModal
      :is-open="confirmModal.isOpen.value"
      title="Delete Product?"
      :message="confirmMessage"
      confirm-text="Yes, delete"
      theme="danger"
      :is-loading="isProductLoading"
      @close="confirmModal.close()"
      @confirm="executeDelete"
    />

    <ConfirmModal
      :is-open="variantConfirmModal.isOpen.value"
      title="Delete Variant?"
      :message="variantConfirmMessage"
      confirm-text="Yes, delete"
      theme="danger"
      :is-loading="isVariantLoading"
      @close="variantConfirmModal.close()"
      @confirm="executeVariantDelete"
    />

    <SuccessModal
      :is-open="successModal.isOpen.value"
      :title="successModal.data.value?.title || ''"
      :message="successModal.data.value?.message || ''"
      @close="successModal.close()"
    />
  </div>
</template>
