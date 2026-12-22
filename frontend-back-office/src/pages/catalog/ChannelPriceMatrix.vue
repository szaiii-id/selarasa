<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAuthStore } from '@/shared/stores/authStore';
import { useSalesChannelStore } from '@/features/catalog/sales-channels/stores/salesChannelStore';
import { useChannelPriceStore } from '@/features/catalog/sales-channels/stores/channelPriceStore';
import { useModifierPriceStore } from '@/features/catalog/sales-channels/stores/modifierPriceStore';
import { useBulkPricingStore } from '@/features/catalog/sales-channels/stores/bulkPricingStore';
import VariantPriceMatrixTable from '@/features/catalog/sales-channels/components/VariantPriceMatrixTable.vue';
import ModifierPriceMatrixTable from '@/features/catalog/sales-channels/components/ModifierPriceMatrixTable.vue';
import BulkPricingPanel from '@/features/catalog/sales-channels/components/BulkPricingPanel.vue';
import type { BulkPricingPayload } from '@/features/catalog/sales-channels/types/salesChannel';

type Tab = 'variants' | 'modifier_options' | 'bulk';

const route = useRoute();
const router = useRouter();
const authStore = useAuthStore();
const channelStore = useSalesChannelStore();
const variantStore = useChannelPriceStore();
const modifierStore = useModifierPriceStore();
const bulkStore = useBulkPricingStore();

const channelId = computed(() => Number(route.params.channelId));
const canEdit = computed(() => ['admin', 'manager'].includes(authStore.user?.role ?? ''));
const activeTab = ref<Tab>('variants');

const search = ref('');
const availability = ref<'' | 'available' | 'unavailable' | 'price_missing'>('');

const load = (id: number): void => {
  if (!Number.isInteger(id) || id <= 0) return;

  // Pinia stores survive a remount, so channel-scoped state must be dropped
  // here as well as on a route-param change.
  modifierStore.reset();
  bulkStore.reset();

  void channelStore.fetchChannel(id);
  void variantStore.fetchVariantMatrix(id);
};

onMounted(() => load(channelId.value));

// Vue reuses the component when only the route param changes.
watch(channelId, (id) => {
  load(id);

  if (activeTab.value === 'modifier_options') {
    void modifierStore.fetchModifierMatrix(id);
  }
});

watch(activeTab, (tab) => {
  if (tab === 'modifier_options' && modifierStore.modifierRows.length === 0) {
    void modifierStore.fetchModifierMatrix(channelId.value);
  }
});

const currentFilters = () => ({
  search: search.value.trim() || undefined,
  availability: availability.value || undefined,
});

const applyFilters = (): void => {
  if (activeTab.value === 'modifier_options') {
    void modifierStore.fetchModifierMatrix(channelId.value, currentFilters());
    return;
  }

  void variantStore.fetchVariantMatrix(channelId.value, currentFilters());
};

const changePage = (page: number): void => {
  if (activeTab.value === 'modifier_options') {
    void modifierStore.fetchModifierMatrix(channelId.value, { ...modifierStore.filters, page });
    return;
  }

  void variantStore.fetchVariantMatrix(channelId.value, { ...variantStore.filters, page });
};

const reloadAll = (): void => {
  void variantStore.fetchVariantMatrix(channelId.value, variantStore.filters);
  void modifierStore.fetchModifierMatrix(channelId.value, modifierStore.filters);
};

const pagination = computed(() =>
  activeTab.value === 'modifier_options' ? modifierStore.pagination : variantStore.pagination,
);

const executeBulk = async (): Promise<void> => {
  const result = await bulkStore.execute(channelId.value);

  if (result !== null) reloadAll();
};
</script>

<template>
  <div class="p-6 space-y-5">
    <header class="flex flex-wrap items-end justify-between gap-3">
      <div>
        <button
          type="button"
          class="text-[11px] font-semibold text-text-secondary hover:text-primary"
          @click="router.push({ name: 'SalesChannelIndex' })"
        >
          ← Sales Channels
        </button>
        <h1 class="text-xl font-bold mt-1">
          Prices · {{ channelStore.currentChannel?.name ?? `Channel #${channelId}` }}
        </h1>
        <p class="text-xs text-text-secondary mt-1">
          Explicit prices for this channel; items without a row cannot be sold here.
        </p>
      </div>

      <div v-if="activeTab !== 'bulk'" class="flex flex-wrap items-end gap-2">
        <div>
          <label for="price-search" class="text-[11px] font-semibold">Search</label>
          <input
            id="price-search"
            v-model="search"
            type="search"
            placeholder="Name, SKU or product"
            class="mt-1 w-48 rounded-xl border border-custom-border bg-white/60 px-3 py-2 text-xs"
            @keyup.enter="applyFilters"
          />
        </div>
        <div>
          <label for="price-availability" class="text-[11px] font-semibold">Availability</label>
          <select
            id="price-availability"
            v-model="availability"
            class="mt-1 rounded-xl border border-custom-border bg-white/60 px-3 py-2 text-xs"
            @change="applyFilters"
          >
            <option value="">All</option>
            <option value="available">Available</option>
            <option value="unavailable">Unavailable</option>
            <option value="price_missing">No channel price</option>
          </select>
        </div>
        <button
          type="button"
          class="rounded-xl border border-custom-border px-4 py-2 text-xs font-semibold hover:bg-white/60"
          @click="applyFilters"
        >
          Apply
        </button>
      </div>
    </header>

    <nav class="flex gap-2" aria-label="Price matrix sections">
      <button
        v-for="tab in [
          { key: 'variants', label: 'Variants' },
          { key: 'modifier_options', label: 'Modifier options' },
          { key: 'bulk', label: 'Bulk pricing' },
        ] as { key: Tab; label: string }[]"
        :key="tab.key"
        type="button"
        class="rounded-xl px-4 py-2 text-xs font-semibold border"
        :class="
          activeTab === tab.key
            ? 'border-primary bg-primary/10 text-primary'
            : 'border-custom-border text-text-secondary hover:bg-white/60'
        "
        @click="activeTab = tab.key"
      >
        {{ tab.label }}
      </button>
    </nav>

    <div v-if="activeTab !== 'bulk'" class="rounded-2xl bg-surface p-5 shadow-sm">
      <VariantPriceMatrixTable
        v-if="activeTab === 'variants'"
        :rows="variantStore.variantRows"
        :is-loading="variantStore.isLoading"
        :error-message="variantStore.errorMessage"
        :can-edit="canEdit"
        @retry="variantStore.fetchVariantMatrix(channelId, variantStore.filters)"
        @save-price="variantStore.saveVariantPrice"
        @update-draft="variantStore.setDraftPrice"
        @toggle-availability="(variantId, available) => variantStore.setVariantAvailability(variantId, available)"
      />

      <ModifierPriceMatrixTable
        v-else
        :rows="modifierStore.modifierRows"
        :is-loading="modifierStore.isLoading"
        :error-message="modifierStore.errorMessage"
        :can-edit="canEdit"
        @retry="modifierStore.fetchModifierMatrix(channelId, modifierStore.filters)"
        @save-price="modifierStore.saveModifierPrice"
        @update-draft="modifierStore.setDraftPrice"
        @toggle-availability="(optionId, available) => modifierStore.setModifierAvailability(optionId, available)"
      />

      <nav
        v-if="pagination.last_page > 1"
        class="mt-4 flex items-center justify-between text-xs"
        aria-label="Pagination"
      >
        <span class="text-text-secondary">
          Page {{ pagination.current_page }} of {{ pagination.last_page }}
          ({{ pagination.total }} items)
        </span>
        <div class="flex gap-2">
          <button
            type="button"
            class="rounded-lg border border-custom-border px-3 py-1.5 font-semibold disabled:opacity-40"
            :disabled="pagination.current_page <= 1"
            @click="changePage(pagination.current_page - 1)"
          >
            Previous
          </button>
          <button
            type="button"
            class="rounded-lg border border-custom-border px-3 py-1.5 font-semibold disabled:opacity-40"
            :disabled="pagination.current_page >= pagination.last_page"
            @click="changePage(pagination.current_page + 1)"
          >
            Next
          </button>
        </div>
      </nav>
    </div>

    <BulkPricingPanel
      v-else
      :draft="bulkStore.draft"
      :preview="bulkStore.preview"
      :is-simulating="bulkStore.isSimulating"
      :is-executing="bulkStore.isExecuting"
      :error-message="bulkStore.errorMessage"
      @update-draft="(patch: Partial<BulkPricingPayload>) => bulkStore.setDraft(patch)"
      @simulate="bulkStore.simulate(channelId)"
      @execute="executeBulk"
    />
  </div>
</template>
