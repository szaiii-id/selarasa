<script setup lang="ts">
import type { Product, StockMode } from '@/features/catalog/products/types/product';

defineProps<{
  products: Product[];
  isLoading: boolean;
  errorMessage: string | null;
  /** False for read-only roles (inventory): no Tambah/Edit/Hapus/Upload controls. */
  canWrite: boolean;
}>();

defineEmits<{
  (e: 'variants', product: Product): void;
  (e: 'edit', product: Product): void;
  (e: 'delete', product: Product): void;
  (e: 'retry'): void;
}>();

const STOCK_MODE_LABELS: Record<StockMode, string> = {
  recipe: 'Recipe',
  direct: 'Direct',
  none: 'None',
};

const stockModeLabel = (mode: StockMode): string => STOCK_MODE_LABELS[mode] ?? mode;

const categoryLabel = (product: Product): string => product.category?.name ?? 'Uncategorized';
</script>

<template>
  <!-- Loading (first page only) -->
  <div v-if="isLoading && products.length === 0" class="p-12 text-center">
    <div
      class="inline-block w-8 h-8 rounded-full border-2 border-primary border-t-transparent animate-spin"
      aria-hidden="true"
    ></div>
    <p class="text-xs text-text-secondary mt-3">Loading menu products…</p>
  </div>

  <!-- Error -->
  <div v-else-if="errorMessage" class="p-12 text-center" role="alert">
    <div class="inline-flex items-center justify-center w-14 h-14 rounded-2xl bg-error/10 text-error mb-3">
      <svg class="w-7 h-7" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
        <path
          stroke-linecap="round"
          stroke-linejoin="round"
          d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"
        />
      </svg>
    </div>
    <p class="text-sm font-semibold text-error">{{ errorMessage }}</p>
    <button
      type="button"
      @click="$emit('retry')"
      class="mt-4 px-4 py-2 rounded-xl bg-primary text-white text-xs font-bold hover:opacity-90 transition"
    >
      Try again
    </button>
  </div>

  <!-- Empty -->
  <div v-else-if="products.length === 0" class="p-12 text-center">
    <div class="inline-flex items-center justify-center w-14 h-14 rounded-2xl bg-primary/10 text-primary mb-3">
      <svg class="w-7 h-7" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
        <path
          stroke-linecap="round"
          stroke-linejoin="round"
          d="M4 6h16M4 12h16M4 18h10"
        />
        <circle cx="19" cy="18" r="2" />
      </svg>
    </div>
    <p class="text-sm font-bold">No menu products yet</p>
    <p class="text-xs text-text-secondary mt-1">
      {{
        canWrite
          ? 'Create your first product to start building the menu'
          : 'There is nothing in the menu catalog yet'
      }}
    </p>
  </div>

  <!-- Table -->
  <div v-else class="overflow-x-auto">
    <table class="w-full text-sm">
      <caption class="sr-only">Menu products with category, stock mode and availability</caption>
      <thead>
        <tr class="bg-white/40 text-text-secondary text-[10px] uppercase tracking-widest">
          <th scope="col" class="text-left px-6 py-4 font-bold">Product</th>
          <th scope="col" class="text-left px-6 py-4 font-bold">Category</th>
          <th scope="col" class="text-left px-6 py-4 font-bold w-28">Stock</th>
          <th scope="col" class="text-left px-6 py-4 font-bold w-44">Status</th>
          <th scope="col" class="text-right px-6 py-4 font-bold w-64">Actions</th>
        </tr>
      </thead>

      <tbody class="divide-y divide-white/60">
        <tr v-for="product in products" :key="product.id" class="hover:bg-white/40 transition">
          <!-- Product -->
          <td class="px-6 py-4">
            <div class="flex items-center gap-3">
              <img
                v-if="product.image_url"
                :src="product.image_url"
                alt=""
                loading="lazy"
                class="w-11 h-11 rounded-xl object-cover border border-white/70 shrink-0"
              />
              <div
                v-else
                class="w-11 h-11 rounded-xl bg-primary/10 text-primary flex items-center justify-center shrink-0"
                aria-hidden="true"
              >
                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h10" />
                  <circle cx="19" cy="18" r="2" />
                </svg>
              </div>

              <div class="min-w-0">
                <p class="font-bold truncate">{{ product.name }}</p>
                <p class="text-[10px] text-text-secondary font-mono mt-0.5 truncate">
                  {{ product.sku }}
                </p>
                <div class="flex flex-wrap gap-1 mt-1">
                  <span
                    v-if="product.is_taxable"
                    class="px-1.5 py-0.5 rounded-md bg-info/10 text-info text-[9px] font-bold uppercase tracking-wider"
                  >
                    Tax
                  </span>
                  <span
                    v-if="product.is_service_chargeable"
                    class="px-1.5 py-0.5 rounded-md bg-warning/10 text-warning text-[9px] font-bold uppercase tracking-wider"
                  >
                    Service
                  </span>
                </div>
              </div>
            </div>
          </td>

          <!-- Category -->
          <td class="px-6 py-4 text-xs text-text-secondary">
            {{ categoryLabel(product) }}
          </td>

          <!-- Stock mode -->
          <td class="px-6 py-4 text-xs font-semibold">
            {{ stockModeLabel(product.stock_mode) }}
          </td>

          <!-- Status -->
          <td class="px-6 py-4">
            <div class="flex flex-col items-start gap-1">
              <span
                class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full border text-[10px] font-bold"
                :class="
                  product.is_active
                    ? 'bg-success/10 text-success border-success/20'
                    : 'bg-text-secondary/10 text-text-secondary border-text-secondary/20'
                "
              >
                <span
                  class="w-1.5 h-1.5 rounded-full"
                  :class="product.is_active ? 'bg-success' : 'bg-text-secondary'"
                  aria-hidden="true"
                ></span>
                {{ product.is_active ? 'Active' : 'Inactive' }}
              </span>

              <!-- Sold-out indicator: only meaningful while the product is active -->
              <span
                v-if="product.is_active"
                class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full border text-[10px] font-bold"
                :class="
                  product.effectively_available
                    ? 'bg-info/10 text-info border-info/20'
                    : 'bg-warning/10 text-warning border-warning/20'
                "
              >
                <span
                  class="w-1.5 h-1.5 rounded-full"
                  :class="product.effectively_available ? 'bg-info' : 'bg-warning'"
                  aria-hidden="true"
                ></span>
                {{ product.effectively_available ? 'Available' : 'Sold out' }}
              </span>
            </div>
          </td>

          <!-- Actions -->
          <td class="px-6 py-4">
            <div class="flex items-center justify-end gap-1.5">
              <button
                type="button"
                @click="$emit('variants', product)"
                :aria-label="`Manage variants of ${product.name}`"
                title="Variants"
                class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold text-text-secondary hover:bg-info/10 hover:text-info transition-colors"
              >
                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M4 7h16M4 12h16M4 17h10" />
                </svg>
                Variants
              </button>

              <template v-if="canWrite">
                <button
                  type="button"
                  @click="$emit('edit', product)"
                  :aria-label="`Edit ${product.name}`"
                  title="Edit"
                  class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold text-text-secondary hover:bg-primary/10 hover:text-primary transition-colors"
                >
                  <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                    <path
                      stroke-linecap="round"
                      stroke-linejoin="round"
                      d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"
                    />
                  </svg>
                  Edit
                </button>

                <button
                  type="button"
                  @click="$emit('delete', product)"
                  :aria-label="`Delete ${product.name}`"
                  title="Delete"
                  class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold text-text-secondary hover:bg-error/10 hover:text-error transition-colors"
                >
                  <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                    <path
                      stroke-linecap="round"
                      stroke-linejoin="round"
                      d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"
                    />
                  </svg>
                  Delete
                </button>
              </template>
            </div>
          </td>
        </tr>
      </tbody>
    </table>
  </div>
</template>
