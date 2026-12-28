<script setup lang="ts">
import type { KdsAllDayCount } from '@shared/types/kds';

const props = defineProps<{
  counts: KdsAllDayCount[];
  activeKey: string | null;
  noMatchMessage: string | null;
  closable?: boolean;
}>();

const emit = defineEmits<{
  (e: 'select', count: KdsAllDayCount): void;
  (e: 'close'): void;
}>();

const countKey = (count: KdsAllDayCount): string =>
  `${count.product_name}\u0000${count.variant_name ?? ''}`;

const select = (count: KdsAllDayCount): void => {
  emit('select', count);
};

const isSelected = (count: KdsAllDayCount): boolean =>
  props.activeKey !== null && props.activeKey === countKey(count);
</script>

<template>
  <aside
    id="kds-active-items-sidebar"
    data-testid="kds-all-day-counts"
    aria-label="Total Item Aktif"
    class="flex h-full w-full flex-col overflow-hidden border-r border-[var(--kds-border)] bg-[var(--kds-surface)]"
  >
    <header class="border-b border-[var(--kds-border)] p-3">
      <div class="flex items-start justify-between gap-2">
        <div class="min-w-0">
          <h2 class="text-base font-bold text-[var(--kds-text-primary)]">
            Total Item Aktif
          </h2>
          <p class="mt-0.5 text-sm text-[var(--kds-text-secondary)]">· seluruh outlet</p>
        </div>
        <button
          v-if="closable"
          type="button"
          data-testid="kds-sidebar-close"
          class="kds-focusable inline-flex h-9 shrink-0 items-center rounded-lg border border-[var(--kds-border)] px-2.5 text-sm font-semibold text-[var(--kds-text-secondary)] hover:bg-[var(--kds-card)]"
          @click="emit('close')"
        >
          Tutup
        </button>
      </div>
      <p class="mt-1.5 text-sm text-[var(--kds-text-secondary)]">
        Hanya item Baru &amp; Diproses
      </p>
    </header>

    <div class="min-h-0 flex-1 overflow-y-auto p-2">
      <p
        v-if="counts.length === 0"
        data-testid="kds-all-day-empty"
        class="px-2 py-4 text-sm text-[var(--kds-text-secondary)]"
      >
        Belum ada item aktif.
      </p>
      <div v-else class="space-y-1.5">
        <button
          v-for="count in counts"
          :key="`${count.product_name}-${count.variant_name ?? ''}`"
          type="button"
          data-testid="kds-all-day-item"
          class="kds-focusable flex min-h-[48px] w-full items-center justify-between gap-2 rounded-lg border px-2.5 py-1.5 text-left text-sm"
          :class="
            isSelected(count)
              ? 'border-[var(--kds-highlight-text)] bg-[var(--kds-highlight-bg)]'
              : 'border-transparent hover:border-[var(--kds-border)] hover:bg-[var(--kds-card-elevated)]'
          "
          :aria-pressed="isSelected(count)"
          @click="select(count)"
        >
          <span class="min-w-0">
            <span class="block truncate font-semibold text-[var(--kds-text-primary)]">
              {{ count.product_name }}
            </span>
            <span v-if="count.variant_name" class="block truncate text-sm text-[var(--kds-text-secondary)]">
              {{ count.variant_name }}
            </span>
          </span>
          <span
            class="inline-flex min-h-[28px] min-w-[28px] shrink-0 items-center justify-center rounded-md bg-[var(--kds-card)] px-1.5 text-sm font-bold tabular-nums text-[var(--kds-sla-warn-text)]"
          >
            {{ count.active_qty }}
          </span>
        </button>
      </div>

      <p
        v-if="noMatchMessage"
        data-testid="kds-all-day-no-match"
        role="status"
        class="mt-2 rounded-lg border border-[var(--kds-border)] bg-[var(--kds-card)] p-2 text-sm text-[var(--kds-text-secondary)]"
      >
        {{ noMatchMessage }}
      </p>
    </div>
  </aside>
</template>
