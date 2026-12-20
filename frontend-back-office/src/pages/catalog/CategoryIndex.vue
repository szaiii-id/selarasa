<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { storeToRefs } from 'pinia';
import { useProductCategoryStore } from '@/features/catalog/categories/stores/productCategoryStore';
import { useAuthStore } from '@/shared/stores/authStore';
import { useTableFilters } from '@/shared/composables/useTableFilters';
import { useModal } from '@/shared/composables/useModal';
import type {
  ProductCategory,
  ProductCategoryFilterState,
  ProductCategoryPayload,
} from '@/features/catalog/categories/types/productCategory';

// ==========================================
// COMPONENTS
// ==========================================
import CategoryPageHeader from '@/features/catalog/categories/components/CategoryPageHeader.vue';
import CategoryFilterBar from '@/features/catalog/categories/components/CategoryFilterBar.vue';
import CategoryTable from '@/features/catalog/categories/components/CategoryTable.vue';
import CategoryPagination from '@/features/catalog/categories/components/CategoryPagination.vue';
import CategoryFormModal from '@/features/catalog/categories/components/CategoryFormModal.vue';
import ConfirmModal from '@shared/components/ConfirmModal.vue';
import SuccessModal from '@/shared/components/common/SuccessModal.vue';

// ==========================================
// STORES
// ==========================================
const categoryStore = useProductCategoryStore();
const authStore = useAuthStore();

const { categories, allCategories, isLoading, errorMessage, validationErrors, pagination } =
  storeToRefs(categoryStore);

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
const loadCategories = () => {
  categoryStore.fetchCategories({
    search: filters.search || undefined,
    parent_id: filters.parent_id ? Number(filters.parent_id) : undefined,
    is_active: filters.is_active === '' ? undefined : filters.is_active === 'true',
    page: filters.page,
    per_page: pagination.value.per_page,
  });
};

const loadParentOptions = () => categoryStore.fetchAllCategories();

const { filters, applyFilters, changePage } = useTableFilters<ProductCategoryFilterState>(
  { search: '', parent_id: '', is_active: '', page: 1 },
  loadCategories,
);

watch(
  () => filters.search,
  () => applyFilters(),
);

watch(
  () => [filters.parent_id, filters.is_active],
  () => applyFilters(),
);

// ==========================================
// MODALS
// ==========================================
const formModal = useModal<ProductCategory | null>(null);
const confirmModal = useModal<{ category: ProductCategory } | null>(null);
const successModal = useModal({ title: '', message: '' });

/** Last 409 message, kept outside the modal so it survives its close. */
const conflictMessage = ref<string | null>(null);
/** General (non-field) failure shown inside the form modal. */
const formError = ref<string | null>(null);

const confirmMessage = computed(() => {
  const name = confirmModal.data.value?.category?.name ?? 'this category';
  return `Delete "${name}"? This cannot be undone from the catalog. Categories with subcategories or products cannot be deleted.`;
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
// ACTIONS
// ==========================================
const openCreate = () => {
  categoryStore.clearErrors();
  formError.value = null;
  formModal.open(null);
};

const openEdit = (category: ProductCategory) => {
  categoryStore.clearErrors();
  formError.value = null;
  formModal.open(category);
};

const handleFormSubmit = async (payload: ProductCategoryPayload) => {
  formError.value = null;
  const editing = formModal.data.value;

  const success = editing
    ? await categoryStore.updateCategory(editing.id, payload)
    : !!(await categoryStore.createCategory(payload));

  if (success) {
    formModal.close();
    successModal.open({
      title: editing ? 'Category updated' : 'Category created',
      message: `Category "${payload.name}" has been ${editing ? 'updated' : 'created'} successfully.`,
    });
    loadCategories();
    loadParentOptions();
    return;
  }

  // 422 stays on the field errors; anything else (409, network) is general.
  if (categoryStore.errorStatus !== null && categoryStore.errorStatus !== 422) {
    formError.value = categoryStore.errorMessage;
  }
};

const askDelete = (category: ProductCategory) => {
  conflictMessage.value = null;
  confirmModal.open({ category });
};

const executeDelete = async () => {
  const category = confirmModal.data.value?.category;
  if (!category) return;

  const success = await categoryStore.deleteCategory(category.id);
  confirmModal.close();

  if (success) {
    successModal.open({
      title: 'Category deleted',
      message: `Category "${category.name}" has been deleted from the catalog.`,
    });
    loadCategories();
    loadParentOptions();
    return;
  }

  if (categoryStore.errorStatus === 409) {
    conflictMessage.value = categoryStore.errorMessage;
  }
};

// ==========================================
// LIFECYCLE
// ==========================================
onMounted(() => {
  loadCategories();
  loadParentOptions();
});
</script>

<template>
  <div class="flex flex-col gap-6 pb-12">

    <CategoryPageHeader :can-write="canWrite" @add="openCreate" />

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
        You can browse the menu catalog, but adding or changing categories is limited to
        admins and managers.
      </div>
    </div>

    <!-- Delete conflict (409) -->
    <div
      v-if="conflictMessage"
      role="alert"
      class="p-4 rounded-2xl bg-error/10 border border-error/20 text-xs text-error flex gap-3 items-start"
    >
      <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
      </svg>
      <div class="flex-1">
        <strong class="block mb-0.5">Cannot delete this category.</strong>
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

    <CategoryFilterBar
      v-model:search="filters.search"
      v-model:parent-id="filters.parent_id"
      v-model:is-active="filters.is_active"
      :parent-options="allCategories"
    />

    <div class="bg-surface/40 backdrop-blur-xl border border-white/60 rounded-3xl shadow-sm flex flex-col relative min-h-[300px] overflow-hidden">
      <CategoryTable
        :categories="categories"
        :is-loading="isLoading"
        :error-message="errorMessage"
        :can-write="canWrite"
        @edit="openEdit"
        @delete="askDelete"
        @retry="loadCategories"
      />

      <CategoryPagination
        :current-page="pagination.current_page"
        :last-page="pagination.last_page"
        :total="pagination.total"
        @prev="prevPage"
        @next="nextPage"
      />
    </div>

    <CategoryFormModal
      :is-open="formModal.isOpen.value"
      :is-loading="isLoading"
      :category-to-edit="formModal.data.value"
      :parent-options="allCategories"
      :errors="validationErrors"
      :general-error="formError"
      @close="formModal.close()"
      @submit="handleFormSubmit"
    />

    <ConfirmModal
      :is-open="confirmModal.isOpen.value"
      title="Delete Category?"
      :message="confirmMessage"
      confirm-text="Yes, delete"
      theme="danger"
      :is-loading="isLoading"
      @close="confirmModal.close()"
      @confirm="executeDelete"
    />

    <SuccessModal
      :is-open="successModal.isOpen.value"
      :title="successModal.data.value?.title || ''"
      :message="successModal.data.value?.message || ''"
      @close="successModal.close()"
    />
  </div>
</template>
