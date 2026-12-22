<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAuthStore } from '@/shared/stores/authStore';
import { useSalesChannelStore } from '@/features/catalog/sales-channels/stores/salesChannelStore';
import { useChannelPriceStore } from '@/features/catalog/sales-channels/stores/channelPriceStore';
import VariantPriceMatrixTable from '@/features/catalog/sales-channels/components/VariantPriceMatrixTable.vue';

const route = useRoute();
const router = useRouter();
const authStore = useAuthStore();
const channelStore = useSalesChannelStore();
const priceStore = useChannelPriceStore();

const channelId = computed(() => Number(route.params.channelId));
const canEdit = computed(() => ['admin', 'manager'].includes(authStore.user?.role ?? ''));

const search = ref('');
const availability = ref<'' | 'available' | 'unavailable' | 'price_missing'>('');

const load = (id: number): void => {
  if (!Number.isInteger(id) || id <= 0) return;

  void channelStore.fetchChannel(id);
  void priceStore.fetchVariantMatrix(id);
};

onMounted(() => load(channelId.value));

// Vue reuses the component when only the route param changes.
watch(channelId, (id) => load(id));

const applyFilters = (): void => {
  void priceStore.fetchVariantMatrix(channelId.value, {
    search: search.value.trim() || undefined,
    availability: availability.value || undefined,
  });
};

const changePage = (page: number): void => {
  void priceStore.fetchVariantMatrix(channelId.value, {
    ...priceStore.filters,
    page,
  });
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

      <div class="flex flex-wrap items-end gap-2">
        <div>
          <label for="price-search" class="text-[11px] font-semibold">Search</label>
          <input
            id="price-search"
            v-model="search"
            type="search"
            placeholder="Variant, SKU or product"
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

    <div class="rounded-2xl bg-surface p-5 shadow-sm">
      <VariantPriceMatrixTable
        :rows="priceStore.variantRows"
        :is-loading="priceStore.isLoading"
        :error-message="priceStore.errorMessage"
        :can-edit="canEdit"
        @retry="priceStore.fetchVariantMatrix(channelId, priceStore.filters)"
        @save-price="priceStore.saveVariantPrice"
        @update-draft="priceStore.setDraftPrice"
        @toggle-availability="(variantId, available) => priceStore.setVariantAvailability(variantId, available)"
      />

      <nav
        v-if="priceStore.pagination.last_page > 1"
        class="mt-4 flex items-center justify-between text-xs"
        aria-label="Pagination"
      >
        <span class="text-text-secondary">
          Page {{ priceStore.pagination.current_page }} of {{ priceStore.pagination.last_page }}
          ({{ priceStore.pagination.total }} items)
        </span>
        <div class="flex gap-2">
          <button
            type="button"
            class="rounded-lg border border-custom-border px-3 py-1.5 font-semibold disabled:opacity-40"
            :disabled="priceStore.pagination.current_page <= 1"
            @click="changePage(priceStore.pagination.current_page - 1)"
          >
            Previous
          </button>
          <button
            type="button"
            class="rounded-lg border border-custom-border px-3 py-1.5 font-semibold disabled:opacity-40"
            :disabled="priceStore.pagination.current_page >= priceStore.pagination.last_page"
            @click="changePage(priceStore.pagination.current_page + 1)"
          >
            Next
          </button>
        </div>
      </nav>
    </div>
  </div>
</template>
