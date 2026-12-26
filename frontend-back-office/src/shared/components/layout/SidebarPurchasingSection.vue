<script setup lang="ts">
import { computed } from 'vue';
import { useRoute } from 'vue-router';

const props = withDefaults(
  defineProps<{
    open: boolean;
    canManage: boolean;
  }>(),
  { canManage: false },
);

const emit = defineEmits<{
  (e: 'update:open', value: boolean): void;
}>();

const route = useRoute();
const isPurchasingActive = computed(() => route.path.startsWith('/purchasing'));

const toggle = (): void => {
  emit('update:open', !props.open);
};
</script>

<template>
  <div class="space-y-1">
    <button
      type="button"
      data-testid="purchasing-sidebar-toggle"
      @click="toggle"
      :class="[
        'w-full flex items-center gap-3 px-4 py-3 rounded-xl text-sm font-medium transition-colors duration-300',
        isPurchasingActive
          ? 'text-primary bg-primary/10'
          : 'text-text-secondary hover:bg-white/50 hover:text-text-primary hover:shadow-sm',
      ]"
    >
      <svg
        class="w-5 h-5 shrink-0 transition-colors"
        :class="isPurchasingActive ? 'text-primary' : 'text-text-secondary'"
        viewBox="0 0 24 24"
        fill="none"
        stroke="currentColor"
        stroke-width="2"
        stroke-linecap="round"
        stroke-linejoin="round"
      >
        <path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2" />
        <path d="M9 3h6v4H9zM9 12h6M9 16h4" />
      </svg>
      <span>Pembelian</span>
      <svg
        class="w-4 h-4 ml-auto shrink-0 transition-transform duration-200"
        :class="open ? 'rotate-180' : ''"
        fill="none"
        stroke="currentColor"
        stroke-width="2.5"
        viewBox="0 0 24 24"
      >
        <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
      </svg>
    </button>

    <Transition
      enter-active-class="transition-[max-height,opacity] duration-200 ease-out overflow-hidden"
      enter-from-class="max-h-0 opacity-0"
      enter-to-class="max-h-96 opacity-100"
      leave-active-class="transition-[max-height,opacity] duration-150 ease-in overflow-hidden"
      leave-from-class="max-h-96 opacity-100"
      leave-to-class="max-h-0 opacity-0"
    >
      <div v-if="open" class="ml-4 pl-3 border-l-2 border-primary/20 space-y-0.5">
        <router-link to="/purchasing/suppliers" custom v-slot="{ navigate, href }">
          <a
            :href="href"
            @click="navigate"
            :class="[
              'flex items-center gap-3 px-3 py-2 rounded-lg text-xs font-medium transition-colors duration-200',
              route.path.startsWith('/purchasing/suppliers')
                ? 'bg-primary text-surface shadow-sm'
                : 'text-text-secondary hover:bg-white/60 hover:text-text-primary',
            ]"
          >
            <span>Supplier</span>
          </a>
        </router-link>

        <router-link v-if="canManage" to="/purchasing/purchase-orders" custom v-slot="{ navigate, href }">
          <a
            :href="href"
            @click="navigate"
            :class="[
              'flex items-center gap-3 px-3 py-2 rounded-lg text-xs font-medium transition-colors duration-200',
              route.path.startsWith('/purchasing/purchase-orders')
                ? 'bg-primary text-surface shadow-sm'
                : 'text-text-secondary hover:bg-white/60 hover:text-text-primary',
            ]"
          >
            <span>Purchase Order</span>
          </a>
        </router-link>

        <router-link to="/purchasing/goods-receipts" custom v-slot="{ navigate, href }">
          <a
            :href="href"
            @click="navigate"
            :class="[
              'flex items-center gap-3 px-3 py-2 rounded-lg text-xs font-medium transition-colors duration-200',
              route.path.startsWith('/purchasing/goods-receipts')
                ? 'bg-primary text-surface shadow-sm'
                : 'text-text-secondary hover:bg-white/60 hover:text-text-primary',
            ]"
          >
            <span>Penerimaan Barang</span>
          </a>
        </router-link>

        <router-link v-if="canManage" to="/purchasing/invoices" custom v-slot="{ navigate, href }">
          <a
            :href="href"
            @click="navigate"
            :class="[
              'flex items-center gap-3 px-3 py-2 rounded-lg text-xs font-medium transition-colors duration-200',
              route.path.startsWith('/purchasing/invoices')
                ? 'bg-primary text-surface shadow-sm'
                : 'text-text-secondary hover:bg-white/60 hover:text-text-primary',
            ]"
          >
            <span>Invoice Supplier</span>
          </a>
        </router-link>

        <router-link v-if="canManage" to="/purchasing/payments" custom v-slot="{ navigate, href }">
          <a
            :href="href"
            @click="navigate"
            :class="[
              'flex items-center gap-3 px-3 py-2 rounded-lg text-xs font-medium transition-colors duration-200',
              route.path.startsWith('/purchasing/payments')
                ? 'bg-primary text-surface shadow-sm'
                : 'text-text-secondary hover:bg-white/60 hover:text-text-primary',
            ]"
          >
            <span>Pembayaran Supplier</span>
          </a>
        </router-link>

        <router-link v-if="canManage" to="/purchasing/ap-aging" custom v-slot="{ navigate, href }">
          <a
            :href="href"
            @click="navigate"
            :class="[
              'flex items-center gap-3 px-3 py-2 rounded-lg text-xs font-medium transition-colors duration-200',
              route.path.startsWith('/purchasing/ap-aging')
                ? 'bg-primary text-surface shadow-sm'
                : 'text-text-secondary hover:bg-white/60 hover:text-text-primary',
            ]"
          >
            <span>AP Aging</span>
          </a>
        </router-link>
      </div>
    </Transition>
  </div>
</template>
