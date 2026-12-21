<script setup lang="ts">
import type { ModifierGroup } from '../types/modifier';

defineProps<{
  groups: ModifierGroup[];
  isLoading: boolean;
  errorMessage: string | null;
  canWrite: boolean;
}>();

const emit = defineEmits<{
  (e: 'open', group: ModifierGroup): void;
  (e: 'edit', group: ModifierGroup): void;
  (e: 'delete', group: ModifierGroup): void;
  (e: 'retry'): void;
}>();

const typeLabel = (type: string): string =>
  type === 'single' ? 'Single choice' : 'Multiple choice';
</script>

<template>
  <div class="flex-1">
    <!-- Loading -->
    <div v-if="isLoading" class="flex items-center justify-center py-16 text-sm text-text-secondary">
      Loading modifier groups...
    </div>

    <!-- Error -->
    <div v-else-if="errorMessage" role="alert" class="p-6 text-sm text-error flex flex-col items-center gap-3">
      <span>{{ errorMessage }}</span>
      <button
        type="button"
        class="px-4 py-2 rounded-xl border border-error/30 text-xs font-semibold hover:bg-error/5"
        @click="emit('retry')"
      >
        Try again
      </button>
    </div>

    <!-- Empty -->
    <div v-else-if="groups.length === 0" class="py-16 text-center">
      <p class="text-sm font-semibold">No modifier groups yet</p>
      <p class="text-xs text-text-secondary mt-1">
        Create a group such as "Pilihan Susu" or "Level Gula" to start.
      </p>
    </div>

    <!-- Desktop table -->
    <div v-else class="hidden md:block overflow-x-auto">
      <table class="w-full text-left text-sm">
        <caption class="sr-only">Modifier groups</caption>
        <thead class="text-[10px] uppercase tracking-widest text-text-secondary border-b border-white/60">
          <tr>
            <th scope="col" class="px-5 py-3 font-bold">Group</th>
            <th scope="col" class="px-5 py-3 font-bold">Selection</th>
            <th scope="col" class="px-5 py-3 font-bold">Min / Max</th>
            <th scope="col" class="px-5 py-3 font-bold">Options</th>
            <th scope="col" class="px-5 py-3 font-bold">Products</th>
            <th scope="col" class="px-5 py-3 font-bold">Status</th>
            <th scope="col" class="px-5 py-3 font-bold text-right">Actions</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="group in groups" :key="group.id" class="border-b border-white/40 last:border-0 hover:bg-white/30 transition">
            <td class="px-5 py-4">
              <button type="button" class="text-left font-semibold hover:text-primary" @click="emit('open', group)">
                {{ group.name }}
              </button>
              <p class="text-[10px] text-text-secondary">v{{ group.version }}</p>
            </td>
            <td class="px-5 py-4 text-xs">{{ typeLabel(group.selection_type) }}</td>
            <td class="px-5 py-4 text-xs tabular-nums">{{ group.min_select }} / {{ group.max_select }}</td>
            <td class="px-5 py-4 text-xs tabular-nums">{{ group.options_count ?? 0 }}</td>
            <td class="px-5 py-4 text-xs tabular-nums">{{ group.products_count ?? 0 }}</td>
            <td class="px-5 py-4">
              <span
                class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-bold uppercase tracking-wide"
                :class="group.is_active ? 'bg-success/10 text-success' : 'bg-black/5 text-text-secondary'"
              >
                <span class="w-1.5 h-1.5 rounded-full" :class="group.is_active ? 'bg-success' : 'bg-text-secondary'" aria-hidden="true" />
                {{ group.is_active ? 'Active' : 'Inactive' }}
              </span>
            </td>
            <td class="px-5 py-4">
              <div class="flex justify-end gap-2">
                <button
                  type="button"
                  class="px-3 py-1.5 rounded-lg border border-custom-border text-xs font-semibold hover:bg-white/60"
                  @click="emit('open', group)"
                >
                  Open
                </button>
                <template v-if="canWrite">
                  <button
                    type="button"
                    class="px-3 py-1.5 rounded-lg border border-custom-border text-xs font-semibold hover:bg-white/60"
                    @click="emit('edit', group)"
                  >
                    Edit
                  </button>
                  <button
                    type="button"
                    class="px-3 py-1.5 rounded-lg border border-error/30 text-xs font-semibold text-error hover:bg-error/5"
                    @click="emit('delete', group)"
                  >
                    Delete
                  </button>
                </template>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- Mobile cards -->
    <ul v-if="!isLoading && !errorMessage && groups.length > 0" class="md:hidden divide-y divide-white/40">
      <li v-for="group in groups" :key="group.id" class="p-4 space-y-2">
        <div class="flex items-start justify-between gap-3">
          <button type="button" class="text-left font-semibold" @click="emit('open', group)">
            {{ group.name }}
          </button>
          <span
            class="px-2 py-0.5 rounded-full text-[10px] font-bold uppercase"
            :class="group.is_active ? 'bg-success/10 text-success' : 'bg-black/5 text-text-secondary'"
          >
            {{ group.is_active ? 'Active' : 'Inactive' }}
          </span>
        </div>
        <p class="text-xs text-text-secondary">
          {{ typeLabel(group.selection_type) }} &middot; min {{ group.min_select }} / max {{ group.max_select }}
          &middot; {{ group.options_count ?? 0 }} options
        </p>
        <div class="flex gap-2">
          <button type="button" class="px-3 py-1.5 rounded-lg border border-custom-border text-xs font-semibold" @click="emit('open', group)">
            Open
          </button>
          <template v-if="canWrite">
            <button type="button" class="px-3 py-1.5 rounded-lg border border-custom-border text-xs font-semibold" @click="emit('edit', group)">
              Edit
            </button>
            <button type="button" class="px-3 py-1.5 rounded-lg border border-error/30 text-xs font-semibold text-error" @click="emit('delete', group)">
              Delete
            </button>
          </template>
        </div>
      </li>
    </ul>
  </div>
</template>
