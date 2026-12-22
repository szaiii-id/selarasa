<script setup lang="ts">
import type { SalesChannel } from '../types/salesChannel';

defineProps<{
  channels: SalesChannel[];
  isLoading: boolean;
  errorMessage: string | null;
  canManageMaster: boolean;
}>();

const emit = defineEmits<{
  (e: 'retry'): void;
  (e: 'select', channel: SalesChannel): void;
  (e: 'prices', channel: SalesChannel): void;
  (e: 'edit', channel: SalesChannel): void;
  (e: 'delete', channel: SalesChannel): void;
}>();

const typeLabel = (type: string): string =>
  type === 'aggregator' ? 'Aggregator' : 'Direct';

const outletLabel = (channel: SalesChannel): string => {
  if (channel.outlet_setting === undefined) return '—';
  if (channel.outlet_setting === null) return 'No config';

  return channel.outlet_setting.is_active ? 'Open' : 'Closed';
};
</script>

<template>
  <div class="flex-1">
    <!-- Loading -->
    <div v-if="isLoading" class="flex items-center justify-center py-16 text-sm text-text-secondary">
      Loading sales channels...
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
    <div v-else-if="channels.length === 0" class="py-16 text-center">
      <p class="text-sm font-semibold">No sales channels yet</p>
      <p class="text-xs text-text-secondary mt-1">
        Create a channel such as "GoFood" or "Dine In" to start.
      </p>
    </div>

    <!-- Table -->
    <div v-else class="overflow-x-auto">
      <table class="w-full text-left text-sm">
        <caption class="sr-only">Sales channels</caption>
        <thead class="text-[10px] uppercase tracking-widest text-text-secondary border-b border-white/60">
          <tr>
            <th scope="col" class="px-5 py-3 font-bold">Channel</th>
            <th scope="col" class="px-5 py-3 font-bold">Type</th>
            <th scope="col" class="px-5 py-3 font-bold">Master</th>
            <th scope="col" class="px-5 py-3 font-bold">Outlet</th>
            <th scope="col" class="px-5 py-3 font-bold text-right">Actions</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="channel in channels"
            :key="channel.id"
            class="border-b border-white/40 last:border-0 hover:bg-white/30 transition"
          >
            <td class="px-5 py-4">
              <div class="flex items-center gap-2">
                <span class="font-semibold">{{ channel.name }}</span>
                <span
                  v-if="channel.is_default"
                  class="px-2 py-0.5 rounded-full bg-primary/10 text-primary text-[10px] font-bold uppercase tracking-wide"
                >
                  Default
                </span>
              </div>
              <p class="text-[10px] text-text-secondary font-mono">{{ channel.code }}</p>
            </td>
            <td class="px-5 py-4 text-xs">{{ typeLabel(channel.channel_type) }}</td>
            <td class="px-5 py-4">
              <span
                class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-bold uppercase tracking-wide"
                :class="channel.is_active ? 'bg-success/10 text-success' : 'bg-black/5 text-text-secondary'"
              >
                <span
                  class="w-1.5 h-1.5 rounded-full"
                  :class="channel.is_active ? 'bg-success' : 'bg-text-secondary'"
                  aria-hidden="true"
                />
                {{ channel.is_active ? 'Active' : 'Inactive' }}
              </span>
            </td>
            <td class="px-5 py-4 text-xs">{{ outletLabel(channel) }}</td>
            <td class="px-5 py-4">
              <div class="flex justify-end gap-2">
                <button
                  type="button"
                  class="px-3 py-1.5 rounded-lg border border-custom-border text-xs font-semibold hover:bg-white/60"
                  @click="emit('prices', channel)"
                >
                  Prices
                </button>
                <button
                  type="button"
                  class="px-3 py-1.5 rounded-lg border border-custom-border text-xs font-semibold hover:bg-white/60"
                  @click="emit('select', channel)"
                >
                  Outlet settings
                </button>
                <template v-if="canManageMaster">
                  <button
                    type="button"
                    class="px-3 py-1.5 rounded-lg border border-custom-border text-xs font-semibold hover:bg-white/60"
                    @click="emit('edit', channel)"
                  >
                    Edit
                  </button>
                  <button
                    type="button"
                    class="px-3 py-1.5 rounded-lg border border-error/30 text-error text-xs font-semibold hover:bg-error/5 disabled:opacity-40"
                    :disabled="channel.is_default"
                    :title="channel.is_default ? 'The default channel cannot be deleted' : undefined"
                    @click="emit('delete', channel)"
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
  </div>
</template>
