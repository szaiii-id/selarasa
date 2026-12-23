<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { useOrderStore } from '@/features/orders/stores/orderStore';
import OrderFilterBar from '@/features/orders/components/OrderFilterBar.vue';
import OrderTable from '@/features/orders/components/OrderTable.vue';
import OrderDetailModal from '@/features/orders/components/OrderDetailModal.vue';
import type { BackOfficeOrderFilters } from '@shared/types/order';

const orderStore = useOrderStore();

const filters = ref<BackOfficeOrderFilters>({});
const isDetailOpen = ref(false);

onMounted(() => {
  void orderStore.fetchOrders();
});

const applyFilters = (next: BackOfficeOrderFilters): void => {
  filters.value = next;
  void orderStore.fetchOrders({ ...next, page: 1 });
};

const changePage = (page: number): void => {
  void orderStore.fetchOrders({ ...filters.value, page });
};

const openDetail = async (orderId: number): Promise<void> => {
  isDetailOpen.value = true;
  await orderStore.fetchOrder(orderId);
};

const closeDetail = (): void => {
  isDetailOpen.value = false;
  orderStore.clearDetail();
};

const submitVoid = async (payload: {
  expected_version: number;
  reason: string;
  idempotency_key: string;
}): Promise<void> => {
  const order = orderStore.detail;
  if (order === null) return;

  await orderStore.voidOrder(
    order.id,
    { expected_version: payload.expected_version, reason: payload.reason },
    payload.idempotency_key,
  );
};
</script>

<template>
  <div class="space-y-5 animate-fade-in">
    <header>
      <h1 class="text-2xl font-black tracking-tight">Pesanan</h1>
      <p class="mt-1 text-xs text-text-secondary">
        Monitoring seluruh transaksi POS: finansial, HPP, mutasi stok, dan pembatalan.
      </p>
    </header>

    <OrderFilterBar :is-loading="orderStore.isLoading" @filter-change="applyFilters" />

    <OrderTable
      :orders="orderStore.orders"
      :is-loading="orderStore.isLoading"
      :error-message="orderStore.errorMessage"
      :pagination="orderStore.pagination"
      @view="openDetail"
      @page-change="changePage"
      @retry="orderStore.fetchOrders({ ...filters })"
    />

    <OrderDetailModal
      :is-open="isDetailOpen"
      :order="orderStore.detail"
      :is-loading="orderStore.isDetailLoading"
      :error-message="orderStore.detailError"
      :is-voiding="orderStore.isVoiding"
      :void-error="orderStore.voidError"
      :void-replayed="orderStore.voidReplayed"
      @close="closeDetail"
      @void="submitVoid"
    />
  </div>
</template>
