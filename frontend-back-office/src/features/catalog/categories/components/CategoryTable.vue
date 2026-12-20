<script setup lang="ts">
import { computed } from 'vue';
import type { ProductCategory } from '@/features/catalog/categories/types/productCategory';

const props = defineProps<{
  categories: ProductCategory[];
  isLoading: boolean;
  errorMessage: string | null;
  /** False for read-only roles (inventory): no Tambah/Edit/Hapus controls. */
  canWrite: boolean;
}>();

defineEmits<{
  (e: 'edit', category: ProductCategory): void;
  (e: 'delete', category: ProductCategory): void;
  (e: 'retry'): void;
}>();

interface CategoryRow {
  category: ProductCategory;
  depth: number;
  /** Child whose parent is not on the current page. */
  missingParent: boolean;
}

// ==========================================
// TREE
// ==========================================
/**
 * Flatten the two-level tree so a parent always renders directly above its
 * subcategories, even when the API page starts with a child row. Children
 * whose parent is on another page stay indented and are labelled as
 * subcategories instead of looking like roots.
 */
const rows = computed<CategoryRow[]>(() => {
  const byId = new Map(props.categories.map((category) => [category.id, category]));
  const childrenByParent = new Map<number, ProductCategory[]>();

  for (const category of props.categories) {
    if (category.parent_id === null) continue;
    const siblings = childrenByParent.get(category.parent_id) ?? [];
    siblings.push(category);
    childrenByParent.set(category.parent_id, siblings);
  }

  const result: CategoryRow[] = [];
  const visited = new Set<number>();

  const push = (category: ProductCategory, depth: number, missingParent: boolean) => {
    if (visited.has(category.id)) return;
    visited.add(category.id);
    result.push({ category, depth, missingParent });
  };

  for (const category of props.categories) {
    if (category.parent_id !== null) continue;
    push(category, 0, false);
    for (const child of childrenByParent.get(category.id) ?? []) {
      push(child, 1, false);
    }
  }

  // Leftovers: children whose parent is not part of this page.
  for (const category of props.categories) {
    push(category, category.parent_id === null ? 0 : 1, category.parent_id !== null);
  }

  return result;
});
</script>

<template>
  <!-- Loading (first page only) -->
  <div v-if="isLoading && categories.length === 0" class="p-12 text-center">
    <div
      class="inline-block w-8 h-8 rounded-full border-2 border-primary border-t-transparent animate-spin"
      aria-hidden="true"
    ></div>
    <p class="text-xs text-text-secondary mt-3">Loading menu categories…</p>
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
  <div v-else-if="categories.length === 0" class="p-12 text-center">
    <div class="inline-flex items-center justify-center w-14 h-14 rounded-2xl bg-primary/10 text-primary mb-3">
      <svg class="w-7 h-7" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
        <path
          stroke-linecap="round"
          stroke-linejoin="round"
          d="M3 7v10a2 2 0 002 2h14a2 2 0 002-2V9a2 2 0 00-2-2h-6l-2-2H5a2 2 0 00-2 2z"
        />
      </svg>
    </div>
    <p class="text-sm font-bold">No menu categories yet</p>
    <p class="text-xs text-text-secondary mt-1">
      {{
        canWrite
          ? 'Create your first category to start grouping the menu'
          : 'There is nothing in the menu catalog yet'
      }}
    </p>
  </div>

  <!-- Table -->
  <div v-else class="overflow-x-auto">
    <table class="w-full text-sm">
      <caption class="sr-only">Menu categories grouped by parent category</caption>
      <thead>
        <tr class="bg-white/40 text-text-secondary text-[10px] uppercase tracking-widest">
          <th scope="col" class="text-left px-6 py-4 font-bold">Category</th>
          <th scope="col" class="text-left px-6 py-4 font-bold w-20">Order</th>
          <th scope="col" class="text-left px-6 py-4 font-bold w-32">Status</th>
          <th v-if="canWrite" scope="col" class="text-right px-6 py-4 font-bold w-44">
            Actions
          </th>
        </tr>
      </thead>

      <tbody class="divide-y divide-white/60">
        <tr
          v-for="row in rows"
          :key="row.category.id"
          :data-depth="row.depth"
          class="hover:bg-white/40 transition"
        >
          <!-- Category + hierarchy -->
          <td class="px-6 py-4">
            <div class="flex items-center gap-3">
              <!-- Subcategory connector -->
              <span v-if="row.depth > 0" class="w-6 flex justify-center text-disabled" aria-hidden="true">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M9 6v6a3 3 0 003 3h5" />
                  <path stroke-linecap="round" stroke-linejoin="round" d="M14 12l3 3-3 3" />
                </svg>
              </span>

              <div
                class="w-9 h-9 rounded-xl flex items-center justify-center shrink-0"
                :class="
                  row.depth > 0
                    ? 'bg-info/10 text-info'
                    : 'bg-primary/10 text-primary'
                "
              >
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                  <path
                    v-if="row.depth === 0"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    d="M3 7v10a2 2 0 002 2h14a2 2 0 002-2V9a2 2 0 00-2-2h-6l-2-2H5a2 2 0 00-2 2z"
                  />
                  <path
                    v-else
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    d="M7 7h.01M7 3h5a2 2 0 012 2v14a2 2 0 01-2 2H7a2 2 0 01-2-2V5a2 2 0 012-2zm10 4l-3 3 3 3"
                  />
                </svg>
              </div>

              <div class="min-w-0">
                <p class="font-bold flex items-center gap-2 flex-wrap">
                  <span class="truncate">{{ row.category.name }}</span>
                  <span
                    v-if="row.depth > 0"
                    class="px-1.5 py-0.5 rounded-md bg-info/10 text-info text-[9px] font-bold uppercase tracking-wider"
                  >
                    {{ row.missingParent ? 'Subcategory' : 'Sub' }}
                  </span>
                </p>
                <p class="text-[10px] text-text-secondary font-mono mt-0.5 truncate">
                  {{ row.category.slug }}
                </p>
              </div>
            </div>
          </td>

          <!-- Sort order -->
          <td class="px-6 py-4 text-xs text-text-secondary tabular-nums">
            {{ row.category.sort_order }}
          </td>

          <!-- Status -->
          <td class="px-6 py-4">
            <span
              class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full border text-[10px] font-bold"
              :class="
                row.category.is_active
                  ? 'bg-success/10 text-success border-success/20'
                  : 'bg-text-secondary/10 text-text-secondary border-text-secondary/20'
              "
            >
              <span
                class="w-1.5 h-1.5 rounded-full"
                :class="row.category.is_active ? 'bg-success' : 'bg-text-secondary'"
                aria-hidden="true"
              ></span>
              {{ row.category.is_active ? 'Active' : 'Inactive' }}
            </span>
          </td>

          <!-- Actions -->
          <td v-if="canWrite" class="px-6 py-4">
            <div class="flex items-center justify-end gap-1.5">
              <button
                type="button"
                @click="$emit('edit', row.category)"
                :aria-label="`Edit ${row.category.name}`"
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
                @click="$emit('delete', row.category)"
                :aria-label="`Delete ${row.category.name}`"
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
            </div>
          </td>
        </tr>
      </tbody>
    </table>
  </div>
</template>
