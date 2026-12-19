<script setup lang="ts">
import { computed, ref } from 'vue';
import { formatCurrency } from '@/shared/utils/currency';
import type { CartItem, Product } from '@/features/cashier/types/cashier';

const props = defineProps<{
  products: Product[];
  categories: string[];
  cart: CartItem[];
  isLocked: boolean;
}>();

const emit = defineEmits<{
  (e: 'add', product: Product): void;
}>();

const selectedCategory = ref('All');
const searchQuery = ref('');

const filteredProducts = computed(() =>
  props.products.filter((product) => {
    const matchCategory =
      selectedCategory.value === 'All' || product.category === selectedCategory.value;
    const matchSearch = product.name.toLowerCase().includes(searchQuery.value.toLowerCase());
    return matchCategory && matchSearch;
  }),
);

const quantityInCart = (id: number): number | undefined =>
  props.cart.find((item) => item.id === id)?.qty;
</script>

<template>
  <div class="flex-1 flex flex-col min-w-0 bg-surface/50 backdrop-blur-md border border-white/60 shadow-[0_8px_30px_rgb(0,0,0,0.04)] rounded-3xl overflow-hidden">
    <div class="p-5 border-b border-custom-border/50 bg-surface/40 shrink-0">
      <div class="flex items-center justify-between mb-4">
        <h2 class="text-xl font-bold text-text-primary">Product Catalog</h2>
        <div class="relative">
          <svg aria-hidden="true" class="w-5 h-5 absolute left-3 top-1/2 -translate-y-1/2 text-text-secondary" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
          </svg>
          <input
            v-model="searchQuery"
            type="text"
            aria-label="Search products"
            placeholder="Search products..."
            class="pl-10 pr-4 py-2 bg-surface/80 border border-custom-border/60 rounded-xl text-sm w-48 lg:w-64 outline-none focus-visible:border-primary focus-visible:ring-2 focus-visible:ring-primary/20 transition-colors"
          />
        </div>
      </div>

      <div class="flex gap-2 overflow-x-auto pb-2 scrollbar-hide">
        <button
          v-for="cat in categories"
          :key="cat"
          @click="selectedCategory = cat"
          class="px-4 py-2 rounded-xl text-sm font-semibold whitespace-nowrap transition-colors cursor-pointer"
          :class="selectedCategory === cat ? 'bg-primary text-surface shadow-md shadow-primary/20' : 'bg-surface text-text-secondary hover:bg-primary/5 border border-custom-border/50'"
        >
          {{ cat }}
        </button>
      </div>
    </div>

    <slot name="banners" />

    <div class="flex-1 p-5 overflow-y-auto bg-transparent">
      <div class="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-4 gap-4">
        <div
          v-for="product in filteredProducts"
          :key="product.id"
          @click="emit('add', product)"
          class="bg-surface border border-custom-border/40 rounded-2xl p-4 cursor-pointer hover:border-primary/50 hover:shadow-lg hover:-translate-y-1 transition-[border-color,box-shadow,transform] group flex flex-col relative"
          :class="{ 'opacity-50 grayscale cursor-not-allowed pointer-events-none': isLocked }"
        >
          <div v-if="quantityInCart(product.id)" class="absolute top-2 right-2 w-6 h-6 bg-primary text-surface text-xs font-bold flex items-center justify-center rounded-full shadow-md z-10">
            {{ quantityInCart(product.id) }}
          </div>

          <div class="w-full aspect-square bg-background rounded-xl mb-3 flex items-center justify-center text-primary/70 group-hover:bg-primary/5 group-hover:text-primary transition-colors">
            <svg v-if="product.category === 'Coffee' || product.category === 'Non-Coffee'" aria-hidden="true" class="w-12 h-12" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5">
              <path stroke-linecap="round" stroke-linejoin="round" d="M17 8h1a4 4 0 110 8h-1M3 8h14v9a4 4 0 01-4 4H7a4 4 0 01-4-4V8zM6 2v2M10 2v2M14 2v2" />
            </svg>
            <svg v-else-if="product.category === 'Food'" aria-hidden="true" class="w-12 h-12" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5">
              <path stroke-linecap="round" stroke-linejoin="round" d="M3 2v7a2 2 0 002 2h1a2 2 0 002-2V2M7 2v20M21 15V2a5 5 0 00-5 5v6a2 2 0 002 2h3z" />
            </svg>
            <svg v-else aria-hidden="true" class="w-12 h-12" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5">
              <path stroke-linecap="round" stroke-linejoin="round" d="M12 2a10 10 0 1010 10 4 4 0 01-5-5 4 4 0 01-5-5z" />
              <path stroke-linecap="round" stroke-linejoin="round" d="M8.5 9.5h.01M7 14h.01M12 17h.01M15.5 12h.01" />
            </svg>
          </div>

          <p class="font-bold text-text-primary text-sm line-clamp-2 mb-1 leading-tight">{{ product.name }}</p>
          <div class="mt-auto flex items-center justify-between">
            <p class="font-bold text-primary">{{ formatCurrency(product.price) }}</p>
            <button aria-label="Add to cart" class="w-8 h-8 rounded-full bg-background text-primary flex items-center justify-center group-hover:bg-primary group-hover:text-surface transition-colors cursor-pointer outline-none focus-visible:ring-2 focus-visible:ring-primary">
              <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" /></svg>
            </button>
          </div>
        </div>

        <div v-if="filteredProducts.length === 0" class="col-span-full py-12 flex flex-col items-center justify-center text-text-secondary">
          <p class="font-medium text-lg">No products found</p>
          <p class="text-sm mt-1">Try another keyword or select the "All" category</p>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.scrollbar-hide::-webkit-scrollbar {
  display: none;
}
.scrollbar-hide {
  -ms-overflow-style: none;
  scrollbar-width: none;
}
</style>
