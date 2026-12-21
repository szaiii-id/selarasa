<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { storeToRefs } from 'pinia';
import { useModifierStore } from '@/features/catalog/modifiers/stores/modifierStore';
import { useAuthStore } from '@/shared/stores/authStore';
import { useTableFilters } from '@/shared/composables/useTableFilters';
import { useModal } from '@/shared/composables/useModal';
import type {
  ModifierGroup,
  ModifierGroupFilterState,
  ModifierGroupPayload,
} from '@/features/catalog/modifiers/types/modifier';

import ModifierFilterBar from '@/features/catalog/modifiers/components/ModifierFilterBar.vue';
import ModifierGroupFormModal from '@/features/catalog/modifiers/components/ModifierGroupFormModal.vue';
import ModifierGroupTable from '@/features/catalog/modifiers/components/ModifierGroupTable.vue';
import ModifierPagination from '@/features/catalog/modifiers/components/ModifierPagination.vue';
import ProductModifierAttachPanel from '@/features/catalog/modifiers/components/ProductModifierAttachPanel.vue';
import ModifierSimulatorPanel from '@/features/catalog/modifiers/components/ModifierSimulatorPanel.vue';
import ConfirmModal from '@shared/components/ConfirmModal.vue';
import SuccessModal from '@/shared/components/common/SuccessModal.vue';

const router = useRouter();
const modifierStore = useModifierStore();
const authStore = useAuthStore();

const { groups, isLoading, errorMessage, affectedProducts, validationErrors, pagination } =
  storeToRefs(modifierStore);

const canWrite = computed(() => ['admin', 'manager'].includes(authStore.user?.role ?? ''));

type Tab = 'groups' | 'products' | 'simulator';
const activeTab = ref<Tab>('groups');

const tabs = computed<{ id: Tab; label: string }[]>(() => [
  { id: 'groups', label: 'Groups' },
  { id: 'products', label: 'Product panel' },
  ...(canWrite.value ? [{ id: 'simulator' as Tab, label: 'Simulator' }] : []),
]);

// ==========================================
// FILTERS (URL-synced)
// ==========================================
const loadGroups = () => {
  modifierStore.fetchGroups({
    search: filters.search || undefined,
    selection_type: (filters.selection_type || undefined) as
      | 'single'
      | 'multiple'
      | undefined,
    is_active: filters.is_active === '' ? undefined : filters.is_active === 'true',
    page: filters.page,
    per_page: pagination.value.per_page,
  });
};

const { filters, applyFilters, changePage } = useTableFilters<ModifierGroupFilterState>(
  { search: '', selection_type: '', is_active: '', page: 1 },
  loadGroups,
);

watch(
  () => filters.search,
  () => applyFilters(),
);

watch(
  () => [filters.selection_type, filters.is_active],
  () => applyFilters(),
);

// ==========================================
// MODALS
// ==========================================
const formModal = useModal<ModifierGroup | null>(null);
const confirmModal = useModal<{ group: ModifierGroup } | null>(null);
const successModal = useModal({ title: '', message: '' });

const conflictMessage = ref<string | null>(null);
const formError = ref<string | null>(null);

const confirmMessage = computed(() => {
  const name = confirmModal.data.value?.group?.name ?? 'this group';
  return `Delete "${name}"? Groups that are still attached to a product cannot be deleted.`;
});

const prevPage = () => {
  if (pagination.value.current_page > 1) changePage(pagination.value.current_page - 1);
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
  modifierStore.clearErrors();
  formError.value = null;
  formModal.open(null);
};

const openEdit = (group: ModifierGroup) => {
  modifierStore.clearErrors();
  formError.value = null;
  formModal.open(group);
};

const openDetail = (group: ModifierGroup) => {
  router.push({ name: 'ModifierDetail', params: { groupId: group.id } });
};

const handleFormSubmit = async (payload: ModifierGroupPayload) => {
  formError.value = null;
  const editing = formModal.data.value;

  const result = editing
    ? await modifierStore.updateGroup(editing.id, {
        ...payload,
        expected_version: editing.version,
      })
    : await modifierStore.createGroup(payload);

  if (result) {
    formModal.close();
    successModal.open({
      title: editing ? 'Modifier group updated' : 'Modifier group created',
      message: `Group "${payload.name}" has been ${editing ? 'updated' : 'created'}.`,
    });
    loadGroups();
    return;
  }

  if (modifierStore.errorStatus !== null && modifierStore.errorStatus !== 422) {
    formError.value = modifierStore.errorMessage;
  }
};

const askDelete = (group: ModifierGroup) => {
  conflictMessage.value = null;
  confirmModal.open({ group });
};

const executeDelete = async () => {
  const group = confirmModal.data.value?.group;
  if (!group) return;

  const success = await modifierStore.deleteGroup(group.id);
  confirmModal.close();

  if (success) {
    successModal.open({
      title: 'Modifier group deleted',
      message: `Group "${group.name}" has been deleted.`,
    });
    loadGroups();
    return;
  }

  if (modifierStore.errorStatus === 409) {
    conflictMessage.value = modifierStore.errorMessage;
  }
};

onMounted(loadGroups);
</script>

<template>
  <div class="flex flex-col gap-6 pb-12">
    <!-- Header -->
    <div class="flex flex-wrap items-start justify-between gap-4">
      <div>
        <h1 class="text-2xl font-bold">Modifiers</h1>
        <p class="text-sm text-text-secondary mt-1">
          Groups, options and recipe rules for product customisations.
        </p>
      </div>
      <button
        v-if="canWrite && activeTab === 'groups'"
        type="button"
        class="px-5 py-2.5 rounded-xl bg-primary text-white text-sm font-bold shadow hover:opacity-90 transition"
        @click="openCreate"
      >
        Add modifier group
      </button>
    </div>

    <!-- Read-only notice -->
    <div
      v-if="!canWrite"
      class="p-4 rounded-2xl bg-info/5 border border-info/20 text-xs text-info flex gap-3"
    >
      <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
      </svg>
      <div>
        <strong class="block mb-0.5">Inventory access is read-only.</strong>
        You can browse modifier groups and their rules, but changes are limited to admins and
        managers.
      </div>
    </div>

    <!-- Tabs -->
    <div class="flex gap-2 border-b border-white/60" role="tablist" aria-label="Modifier sections">
      <button
        v-for="tab in tabs"
        :id="`tab-${tab.id}`"
        :key="tab.id"
        type="button"
        role="tab"
        :aria-selected="activeTab === tab.id"
        :class="[
          'px-4 py-2.5 text-sm font-semibold border-b-2 -mb-px transition',
          activeTab === tab.id
            ? 'border-primary text-primary'
            : 'border-transparent text-text-secondary hover:text-text-primary',
        ]"
        @click="activeTab = tab.id"
      >
        {{ tab.label }}
      </button>
    </div>
    <!-- Conflict -->
    <div
      v-if="conflictMessage"
      role="alert"
      class="p-4 rounded-2xl bg-error/10 border border-error/20 text-xs text-error flex items-start gap-3"
    >
      <div class="flex-1">
        <strong class="block mb-0.5">Cannot delete this modifier group.</strong>
        {{ conflictMessage }}
        <ul v-if="affectedProducts.length > 0" class="mt-2 space-y-0.5">
          <li v-for="product in affectedProducts" :key="product.product_id">
            &bull; {{ product.product_name }}
            <span v-if="product.stock_mode">({{ product.stock_mode }})</span>
          </li>
        </ul>
      </div>
      <button
        type="button"
        aria-label="Dismiss conflict message"
        class="p-1 rounded-lg hover:bg-error/10"
        @click="conflictMessage = null"
      >
        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
        </svg>
      </button>
    </div>

    <!-- Groups tab -->
    <section v-if="activeTab === 'groups'" role="tabpanel" aria-labelledby="tab-groups" class="flex flex-col gap-4">
      <ModifierFilterBar
        v-model:search="filters.search"
        v-model:selection-type="filters.selection_type"
        v-model:is-active="filters.is_active"
      />

      <div class="bg-surface/40 backdrop-blur-xl border border-white/60 rounded-3xl shadow-sm flex flex-col relative min-h-[300px] overflow-hidden">
        <ModifierGroupTable
          :groups="groups"
          :is-loading="isLoading"
          :error-message="errorMessage"
          :can-write="canWrite"
          @retry="loadGroups"
          @open="openDetail"
          @edit="openEdit"
          @delete="askDelete"
        />

        <ModifierPagination
          :current-page="pagination.current_page"
          :last-page="pagination.last_page"
          :total="pagination.total"
          @prev="prevPage"
          @next="nextPage"
        />
      </div>
    </section>

    <!-- Product panel tab -->
    <section v-else-if="activeTab === 'products'" role="tabpanel" aria-labelledby="tab-products">
      <ProductModifierAttachPanel :can-write="canWrite" />
    </section>

    <!-- Simulator tab -->
    <section v-else-if="activeTab === 'simulator' && canWrite" role="tabpanel" aria-labelledby="tab-simulator">
      <ModifierSimulatorPanel />
    </section>

    <ModifierGroupFormModal
      :is-open="formModal.isOpen.value"
      :is-loading="isLoading"
      :group-to-edit="formModal.data.value"
      :errors="validationErrors"
      :general-error="formError"
      @close="formModal.close()"
      @submit="handleFormSubmit"
    />

    <ConfirmModal
      :is-open="confirmModal.isOpen.value"
      title="Delete Modifier Group?"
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
