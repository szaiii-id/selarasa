<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useKdsStore } from '@/features/kds/stores/kdsStore';
import { useKdsUiStore } from '@/features/kds/stores/kdsUiStore';
import KdsTicketCard from '@/features/kds/components/KdsTicketCard.vue';
import KdsActiveItemsSidebar from '@/features/kds/components/KdsActiveItemsSidebar.vue';
import { playKdsChime } from '@/features/kds/utils/kdsAudio';
import {
  LANE_LABELS,
  classifyTicketLane,
  formatElapsed,
  isTicketActive,
  shortTicketNumber,
  statusLabel as formatStatusLabel,
  ticketDurationSeconds,
  ticketHasPendingVoid,
  type KdsLane,
} from '@/features/kds/utils/kdsFormat';
import type {
  KdsAllDayCount,
  KdsExpoGroup,
  KdsExpoOverallStatus,
  KdsTicket,
  KdsTicketItem,
} from '@shared/types/kds';

const store = useKdsStore();
const ui = useKdsUiStore();

const nowMs = ref(Date.now());
const syncLocalAt = ref(Date.now());
const highlightKey = ref<string | null>(null);
const laneTab = ref<KdsLane>('new');
const undoTicket = ref<KdsTicket | null>(null);

let tickTimer: ReturnType<typeof setInterval> | null = null;
let pollTimer: ReturnType<typeof setInterval> | null = null;
let undoTimer: ReturnType<typeof setTimeout> | null = null;
let pollInFlight = false;
let trackingReady = false;
const knownTicketIds = new Set<number>();
const knownVoidTicketIds = new Set<number>();

const readOnly = computed(() => !store.canMutate);
const isInitialLoading = computed(
  () => store.isLoading && store.tickets.length === 0 && store.expoGroups.length === 0,
);

const stationOptions = computed(() => store.productionStations);
const selectedStationValue = computed(() => store.selectedStationId ?? '');

const elapsedFor = (ticket: KdsTicket): number => {
  const extra = Math.max(0, Math.floor((nowMs.value - syncLocalAt.value) / 1000));
  return ticket.elapsed_seconds + extra;
};

const expoElapsedText = (ticket: KdsTicket): string =>
  store.scope === 'history'
    ? formatElapsed(ticketDurationSeconds(ticket))
    : formatElapsed(elapsedFor(ticket));

const groupStatusLabel = (status: KdsExpoOverallStatus): string => formatStatusLabel(status);

const groupIdentity = (group: KdsExpoGroup): string =>
  group.table_label?.trim() ||
  group.guest_label?.trim() ||
  group.channel_name?.trim() ||
  'Pesanan Langsung';

const groupStationSummary = (group: KdsExpoGroup): string =>
  group.stations
    .map(
      (station) =>
        `${station.station_name ?? `#${station.station_id}`} (${station.ready_count}/${station.item_count})`,
    )
    .join(' · ');

const groupCanBump = (group: KdsExpoGroup): boolean => {
  if (group.overall_status !== 'ready' || group.has_void_pending_ack) return false;
  if (group.tickets.length === 0) return true;

  return group.tickets.every((ticket) => {
    if (ticketHasPendingVoid(ticket)) return false;
    const activeItems = (ticket.items ?? []).filter((item) => item.status !== 'cancelled');
    if (activeItems.length === 0) return ticket.status === 'ready';

    return ticket.status === 'ready' && activeItems.every((item) => item.status === 'ready');
  });
};

const groupStatusStyle = (status: KdsExpoOverallStatus) => {
  if (status === 'void_pending_ack') {
    return { background: 'var(--kds-void-bg)', color: 'var(--kds-void-text)' };
  }
  if (status === 'new') {
    return { background: 'var(--kds-warn-bg)', color: 'var(--kds-sla-warn-text)' };
  }
  if (status === 'in_progress') {
    return { background: 'var(--kds-info-bg)', color: 'var(--kds-info-text)' };
  }
  if (status === 'ready') {
    return { background: 'var(--kds-ready-bg)', color: 'var(--kds-ready-text)' };
  }
  if (status === 'cancelled') {
    return { background: 'var(--kds-late-bg)', color: 'var(--kds-sla-late-text)' };
  }

  return { background: 'var(--kds-card-elevated)', color: 'var(--kds-text-secondary)' };
};

const resetTracking = (): void => {
  trackingReady = false;
  knownTicketIds.clear();
  knownVoidTicketIds.clear();
};

const detectNewTickets = (): void => {
  const currentIds = new Set(store.tickets.map((ticket) => ticket.id));
  const currentVoidIds = new Set(
    store.tickets.filter((ticket) => ticketHasPendingVoid(ticket)).map((ticket) => ticket.id),
  );

  if (!trackingReady) {
    knownTicketIds.clear();
    knownVoidTicketIds.clear();
    for (const id of currentIds) knownTicketIds.add(id);
    for (const id of currentVoidIds) knownVoidTicketIds.add(id);
    trackingReady = true;
    return;
  }

  const newTickets = store.tickets.filter(
    (ticket) =>
      currentIds.has(ticket.id) &&
      !knownTicketIds.has(ticket.id) &&
      ui.shouldPlaySound(ticket.station?.sound_enabled),
  );
  const newVoidTickets = store.tickets.filter(
    (ticket) =>
      currentVoidIds.has(ticket.id) &&
      !knownVoidTicketIds.has(ticket.id) &&
      ui.shouldPlaySound(ticket.station?.sound_enabled),
  );

  knownTicketIds.clear();
  knownVoidTicketIds.clear();
  for (const id of currentIds) knownTicketIds.add(id);
  for (const id of currentVoidIds) knownVoidTicketIds.add(id);

  if (store.scope !== 'active') return;

  if (newVoidTickets.length > 0) {
    void playKdsChime('void');
  } else if (newTickets.length > 0) {
    void playKdsChime('new');
  }
};

const syncNow = async (options: { reset?: boolean } = {}): Promise<void> => {
  const ok = await store.refresh(options);
  if (ok) detectNewTickets();
};

const poll = async (): Promise<void> => {
  if (pollInFlight || document.hidden) return;
  pollInFlight = true;
  try {
    await syncNow();
  } finally {
    pollInFlight = false;
  }
};

const onStationChange = async (event: Event): Promise<void> => {
  const raw = (event.target as HTMLSelectElement).value;
  const stationId = raw === '' ? null : Number(raw);
  store.setSelectedStation(Number.isFinite(stationId) ? stationId : null);
  highlightKey.value = null;
  resetTracking();
  await syncNow({ reset: true });
};

const changeView = async (next: 'board' | 'expo'): Promise<void> => {
  if (store.view === next) return;
  store.setView(next);
  highlightKey.value = null;
  resetTracking();
  await syncNow({ reset: true });
};

const changeScope = async (next: 'active' | 'history'): Promise<void> => {
  if (store.scope === next) return;
  store.setScope(next);
  highlightKey.value = null;
  resetTracking();
  await syncNow({ reset: true });
};

const toggleScope = async (): Promise<void> => {
  await changeScope(store.scope === 'active' ? 'history' : 'active');
};

const retry = async (): Promise<void> => {
  store.clearFeedback();
  resetTracking();
  await syncNow({ reset: true });
};

const handleItemStatus = async (
  ticket: KdsTicket,
  item: KdsTicketItem,
  status: 'in_progress' | 'ready',
): Promise<void> => {
  await store.updateItemStatus(ticket, item, status);
  detectNewTickets();
};

const clearUndo = (): void => {
  if (undoTimer !== null) {
    clearTimeout(undoTimer);
    undoTimer = null;
  }
  undoTicket.value = null;
};

const showUndo = (ticket: KdsTicket): void => {
  if (undoTimer !== null) {
    clearTimeout(undoTimer);
  }
  undoTicket.value = ticket;
  undoTimer = setTimeout(() => {
    undoTicket.value = null;
    undoTimer = null;
  }, 6000);
};

const handleAction = async (
  ticket: KdsTicket,
  action: 'start_all' | 'ready_all' | 'bump' | 'recall',
): Promise<void> => {
  const updated = await store.ticketAction(ticket, action);
  if (action === 'bump' && updated !== null) {
    showUndo(updated);
  }
  detectNewTickets();
};

const undoBump = async (): Promise<void> => {
  const ticket = undoTicket.value;
  if (ticket === null) return;

  clearUndo();
  await store.ticketAction(ticket, 'recall');
  detectNewTickets();
};

const handleAckVoid = async (ticket: KdsTicket, item: KdsTicketItem): Promise<void> => {
  await store.ackVoid(ticket, item);
  detectNewTickets();
};

const handleBumpGroup = async (group: KdsExpoGroup): Promise<void> => {
  await store.bumpGroup(group);
  detectNewTickets();
};

const countKey = (count: KdsAllDayCount): string =>
  `${count.product_name}\u0000${count.variant_name ?? ''}`;

const totalActiveCount = computed(() =>
  store.allDayCounts.reduce((total, count) => total + count.active_qty, 0),
);

const activeHighlightCount = computed(() => {
  if (highlightKey.value === null) return null;

  return store.allDayCounts.find((count) => countKey(count) === highlightKey.value) ?? null;
});

const visibleTicketIds = computed<Set<number>>(() => {
  const ids = new Set<number>();
  if (store.view === 'expo') {
    for (const group of store.expoGroups) {
      for (const ticket of group.tickets) ids.add(ticket.id);
    }
    return ids;
  }

  for (const ticket of store.tickets) ids.add(ticket.id);
  return ids;
});

const highlightedTicketIds = computed<Set<number>>(() => {
  const count = activeHighlightCount.value;
  if (count === null) return new Set<number>();

  return new Set(count.ticket_ids.filter((id) => visibleTicketIds.value.has(id)));
});

const highlightNoMatchMessage = computed(() =>
  highlightKey.value !== null && highlightedTicketIds.value.size === 0
    ? 'Tidak ada tiket item ini di stasiun terpilih'
    : null,
);

const toggleHighlight = (count: KdsAllDayCount): void => {
  const key = countKey(count);
  highlightKey.value = highlightKey.value === key ? null : key;
};

const isTicketHighlighted = (ticketId: number): boolean =>
  highlightedTicketIds.value.has(ticketId);

const isTicketDimmed = (ticketId: number): boolean =>
  highlightedTicketIds.value.size > 0 && !highlightedTicketIds.value.has(ticketId);

const isGroupHighlighted = (group: KdsExpoGroup): boolean =>
  group.tickets.some((ticket) => isTicketHighlighted(ticket.id));

const isGroupDimmed = (group: KdsExpoGroup): boolean =>
  highlightedTicketIds.value.size > 0 && !isGroupHighlighted(group);

const sortLaneTickets = (tickets: KdsTicket[]): KdsTicket[] =>
  [...tickets].sort((a, b) => {
    const aPending = ticketHasPendingVoid(a) ? 0 : 1;
    const bPending = ticketHasPendingVoid(b) ? 0 : 1;
    if (aPending !== bPending) return aPending - bPending;

    const aTime = a.created_at ? new Date(a.created_at).getTime() : 0;
    const bTime = b.created_at ? new Date(b.created_at).getTime() : 0;
    if (aTime !== bTime) return aTime - bTime;

    return a.id - b.id;
  });

const lanes = computed<Record<KdsLane, KdsTicket[]>>(() => {
  const grouped: Record<KdsLane, KdsTicket[]> = { new: [], in_progress: [], ready: [] };
  for (const ticket of store.tickets) {
    if (!isTicketActive(ticket)) continue;
    grouped[classifyTicketLane(ticket)].push(ticket);
  }

  return {
    new: sortLaneTickets(grouped.new),
    in_progress: sortLaneTickets(grouped.in_progress),
    ready: sortLaneTickets(grouped.ready),
  };
});

const laneTabs: readonly KdsLane[] = ['new', 'in_progress', 'ready'];

const isEditableTarget = (target: EventTarget | null): boolean => {
  if (!(target instanceof HTMLElement)) return false;
  const tag = target.tagName;

  return (
    tag === 'INPUT' ||
    tag === 'SELECT' ||
    tag === 'TEXTAREA' ||
    target.isContentEditable
  );
};

const onKeydown = (event: KeyboardEvent): void => {
  if (event.defaultPrevented || event.ctrlKey || event.metaKey || event.altKey || event.repeat) {
    return;
  }
  if (isEditableTarget(event.target)) return;

  if (event.key === 'Escape') {
    if (highlightKey.value !== null) {
      highlightKey.value = null;
      event.preventDefault();
      return;
    }
    if (!ui.isDesktop && ui.sidebarOpen) {
      ui.setSidebarOpen(false);
      event.preventDefault();
    }
    return;
  }

  if (document.querySelector('[data-kds-popover-open="true"]') !== null) return;

  switch (event.key.toLowerCase()) {
    case '1':
      event.preventDefault();
      void changeView('board');
      break;
    case '2':
      event.preventDefault();
      void changeView('expo');
      break;
    case '3':
      event.preventDefault();
      void toggleScope();
      break;
    case 'a':
      event.preventDefault();
      ui.toggleSidebar();
      break;
    case 'r':
      event.preventDefault();
      void retry();
      break;
    case 't':
      event.preventDefault();
      ui.toggleTheme();
      break;
    default:
      break;
  }
};

const onVisibilityChange = (): void => {
  if (!document.hidden) void poll();
};

watch(
  () => store.lastSyncedAt,
  () => {
    syncLocalAt.value = Date.now();
    nowMs.value = Date.now();
  },
);

onMounted(async () => {
  await store.init();
  detectNewTickets();

  tickTimer = setInterval(() => {
    nowMs.value = Date.now();
  }, 1000);

  pollTimer = setInterval(() => {
    void poll();
  }, 3000);

  document.addEventListener('visibilitychange', onVisibilityChange);
  window.addEventListener('keydown', onKeydown);
});

onBeforeUnmount(() => {
  if (tickTimer !== null) {
    clearInterval(tickTimer);
    tickTimer = null;
  }
  if (pollTimer !== null) {
    clearInterval(pollTimer);
    pollTimer = null;
  }
  if (undoTimer !== null) {
    clearTimeout(undoTimer);
    undoTimer = null;
  }
  document.removeEventListener('visibilitychange', onVisibilityChange);
  window.removeEventListener('keydown', onKeydown);
});
</script>

<template>
  <div
    class="flex min-h-0 flex-1 flex-col bg-[var(--kds-bg)] text-[var(--kds-text-primary)]"
    data-testid="kds-page"
  >
    <div
      data-testid="kds-control-bar"
      class="flex h-[52px] shrink-0 items-center gap-2 overflow-x-auto border-b border-[var(--kds-border)] bg-[var(--kds-surface)] px-3"
    >
      <div
        class="flex shrink-0 items-center gap-1 rounded-lg border border-[var(--kds-border)] bg-[var(--kds-card)]"
        role="group"
        aria-label="Mode tampilan KDS"
      >
        <button
          type="button"
          data-testid="kds-view-board"
          class="kds-focusable inline-flex h-11 items-center rounded-lg border px-3 text-sm font-bold"
          :class="
            store.view === 'board'
              ? 'border-[var(--kds-highlight-text)] bg-[var(--kds-highlight-bg)] text-[var(--kds-text-primary)]'
              : 'border-transparent text-[var(--kds-text-secondary)] hover:bg-[var(--kds-card-elevated)]'
          "
          :aria-pressed="store.view === 'board'"
          @click="changeView('board')"
        >
          Papan
        </button>
        <button
          type="button"
          data-testid="kds-view-expo"
          class="kds-focusable inline-flex h-11 items-center rounded-lg border px-3 text-sm font-bold"
          :class="
            store.view === 'expo'
              ? 'border-[var(--kds-highlight-text)] bg-[var(--kds-highlight-bg)] text-[var(--kds-text-primary)]'
              : 'border-transparent text-[var(--kds-text-secondary)] hover:bg-[var(--kds-card-elevated)]'
          "
          :aria-pressed="store.view === 'expo'"
          @click="changeView('expo')"
        >
          Expo
        </button>
      </div>

      <div
        class="flex shrink-0 items-center gap-1 rounded-lg border border-[var(--kds-border)] bg-[var(--kds-card)]"
        role="group"
        aria-label="Cakupan tiket KDS"
      >
        <button
          type="button"
          data-testid="kds-scope-active"
          class="kds-focusable inline-flex h-11 items-center rounded-lg border px-3 text-sm font-bold"
          :class="
            store.scope === 'active'
              ? 'border-[var(--kds-highlight-text)] bg-[var(--kds-highlight-bg)] text-[var(--kds-text-primary)]'
              : 'border-transparent text-[var(--kds-text-secondary)] hover:bg-[var(--kds-card-elevated)]'
          "
          :aria-pressed="store.scope === 'active'"
          @click="changeScope('active')"
        >
          Aktif
        </button>
        <button
          type="button"
          data-testid="kds-scope-history"
          class="kds-focusable inline-flex h-11 items-center rounded-lg border px-3 text-sm font-bold"
          :class="
            store.scope === 'history'
              ? 'border-[var(--kds-highlight-text)] bg-[var(--kds-highlight-bg)] text-[var(--kds-text-primary)]'
              : 'border-transparent text-[var(--kds-text-secondary)] hover:bg-[var(--kds-card-elevated)]'
          "
          :aria-pressed="store.scope === 'history'"
          @click="changeScope('history')"
        >
          Riwayat
        </button>
      </div>

      <label class="sr-only" for="kds-station-select">Stasiun</label>
      <select
        id="kds-station-select"
        data-testid="kds-station-select"
        :value="selectedStationValue"
        class="kds-focusable h-11 w-44 shrink-0 rounded-lg border border-[var(--kds-border)] bg-[var(--kds-card)] px-2.5 text-sm font-semibold text-[var(--kds-text-primary)]"
        @change="onStationChange"
      >
        <option value="">Semua Stasiun</option>
        <option
          v-for="station in stationOptions"
          :key="station.id"
          :value="station.id"
        >
          {{ station.name }}
        </option>
      </select>

      <button
        type="button"
        data-testid="kds-sidebar-toggle"
        class="kds-focusable inline-flex h-11 shrink-0 items-center rounded-lg border border-[var(--kds-border)] bg-[var(--kds-card)] px-3 text-sm font-bold text-[var(--kds-text-primary)] hover:bg-[var(--kds-card-elevated)]"
        :aria-expanded="ui.sidebarOpen"
        aria-controls="kds-active-items-sidebar"
        @click="ui.toggleSidebar()"
      >
        Total Item Aktif ({{ totalActiveCount }})
      </button>

      <button
        type="button"
        data-testid="kds-refresh-btn"
        class="kds-focusable inline-flex h-11 shrink-0 items-center rounded-lg border border-[var(--kds-border)] bg-[var(--kds-card)] px-3 text-sm font-bold text-[var(--kds-text-primary)] hover:bg-[var(--kds-card-elevated)] disabled:opacity-50"
        :disabled="store.isSyncing"
        @click="retry"
      >
        Muat Ulang
      </button>
    </div>

    <p
      v-if="readOnly"
      data-testid="kds-readonly-banner"
      class="mx-3 mt-2 shrink-0 rounded-lg border border-[var(--kds-info-border)] bg-[var(--kds-info-bg)] px-3 py-2 text-sm font-semibold text-[var(--kds-info-text)]"
    >
      Hanya lihat — hanya Admin, Manager, dan Kitchen yang dapat mengubah status atau
      mengonfirmasi void tiket. Anda tetap dapat memantau antrean dan riwayat.
    </p>

    <p
      v-if="store.errorMessage"
      role="alert"
      data-testid="kds-error"
      class="mx-3 mt-2 flex shrink-0 flex-wrap items-center justify-between gap-2 rounded-lg border border-[var(--kds-danger-border)] bg-[var(--kds-danger-bg)] px-3 py-2 text-sm font-semibold text-[var(--kds-danger-text)]"
    >
      <span>{{ store.errorMessage }}</span>
      <button
        type="button"
        data-testid="kds-error-retry-btn"
        class="kds-focusable inline-flex min-h-[44px] items-center rounded-lg border border-[var(--kds-danger-border)] px-3 text-sm font-bold hover:brightness-110"
        @click="retry"
      >
        Coba Lagi
      </button>
    </p>

    <div class="flex min-h-0 flex-1 overflow-hidden">
      <KdsActiveItemsSidebar
        v-if="ui.isDesktop && ui.sidebarOpen"
        class="w-60 shrink-0"
        :counts="store.allDayCounts"
        :active-key="highlightKey"
        :no-match-message="highlightNoMatchMessage"
        @select="toggleHighlight"
      />

      <div class="flex min-h-0 min-w-0 flex-1 flex-col overflow-hidden">
        <div
          v-if="isInitialLoading"
          data-testid="kds-loading"
          class="flex flex-1 items-center justify-center gap-3 text-base font-semibold text-[var(--kds-text-secondary)]"
        >
          <span
            class="h-5 w-5 animate-spin rounded-full border-2 border-[var(--kds-sla-warn-text)] border-t-transparent"
          ></span>
          Memuat tiket KDS...
        </div>

        <template v-else-if="store.view === 'expo'">
          <div
            v-if="store.expoGroups.length === 0"
            data-testid="kds-expo-empty"
            class="flex flex-1 items-center justify-center p-6 text-center text-base text-[var(--kds-text-secondary)]"
          >
            Belum ada grup tiket untuk ditampilkan.
          </div>

          <div
            v-else
            class="grid min-h-0 flex-1 content-start gap-3 overflow-y-auto p-3 md:grid-cols-2 2xl:grid-cols-3"
          >
            <article
              v-for="group in store.expoGroups"
              :key="group.source_group_key"
              data-testid="kds-expo-group"
              :data-group-key="group.source_group_key"
              :data-highlighted="isGroupHighlighted(group) ? 'true' : 'false'"
              class="flex flex-col gap-3 rounded-[var(--kds-radius-card)] border border-[var(--kds-border)] bg-[var(--kds-card)] p-3 transition-opacity"
              :class="[
                isGroupHighlighted(group) ? 'ring-2 ring-[var(--kds-highlight-text)]' : '',
                isGroupDimmed(group) ? 'opacity-45' : '',
              ]"
            >
              <header
                class="flex items-start justify-between gap-2 border-b border-[var(--kds-border)] pb-2.5"
                :class="group.has_void_pending_ack ? 'kds-void-stripe -mx-3 -mt-3 mb-0 rounded-t-[var(--kds-radius-card)] px-3 pt-3' : ''"
              >
                <div class="min-w-0">
                  <p class="kds-identity truncate text-[var(--kds-text-primary)]">
                    {{ groupIdentity(group) }}
                  </p>
                  <p class="mt-0.5 truncate text-sm text-[var(--kds-text-secondary)]">
                    {{ group.channel_name }}
                    <template v-if="group.latest_ticket_number">
                      · {{ shortTicketNumber(group.latest_ticket_number) }}
                    </template>
                    <template v-if="group.round_no !== null">
                      · Ronde {{ group.round_no }}
                    </template>
                  </p>
                  <p class="mt-1 text-sm text-[var(--kds-text-secondary)]">
                    {{ groupStationSummary(group) }}
                  </p>
                </div>
                <span
                  data-testid="kds-expo-status"
                  class="shrink-0 rounded-full px-2.5 py-1 text-sm font-bold"
                  :style="groupStatusStyle(group.overall_status)"
                >
                  {{ groupStatusLabel(group.overall_status) }}
                </span>
              </header>

              <ul class="space-y-2">
                <li
                  v-for="ticket in group.tickets"
                  :key="ticket.id"
                  data-testid="kds-expo-ticket"
                  class="rounded-[var(--kds-radius-control)] border border-[var(--kds-border)] bg-[var(--kds-card-elevated)] p-2.5"
                >
                  <div class="flex items-center justify-between gap-2">
                    <span
                      class="text-sm font-bold text-[var(--kds-text-primary)]"
                      :title="ticket.ticket_number"
                    >
                      {{ shortTicketNumber(ticket.ticket_number) }}
                    </span>
                    <span class="text-sm font-semibold text-[var(--kds-text-secondary)]">
                      {{ ticket.station?.name ?? `Stasiun #${ticket.station_id}` }} ·
                      {{ formatStatusLabel(ticket.status) }}
                    </span>
                  </div>
                  <p class="mt-1 text-sm text-[var(--kds-text-secondary)]">
                    {{ ticket.items.length }} item ·
                    {{ ticket.items.filter((item) => item.status === 'ready').length }} siap ·
                    <span data-testid="kds-expo-ticket-elapsed">{{ expoElapsedText(ticket) }}</span>
                    <span
                      v-if="ticketHasPendingVoid(ticket)"
                      class="font-bold text-[var(--kds-void-text)]"
                    >
                      · void menunggu
                    </span>
                  </p>
                </li>
              </ul>

              <footer class="flex justify-end">
                <button
                  v-if="store.scope === 'active' && !readOnly"
                  type="button"
                  data-testid="kds-expo-bump-group-btn"
                  class="kds-focusable kds-action-primary inline-flex items-center justify-center rounded-[var(--kds-radius-control)] px-4 text-sm font-bold disabled:cursor-not-allowed"
                  :disabled="!groupCanBump(group) || store.isMutating"
                  :title="groupCanBump(group) ? 'Selesaikan semua tiket grup' : 'Semua tiket harus Siap'"
                  @click="handleBumpGroup(group)"
                >
                  Selesaikan Semua
                </button>
                <span
                  v-else-if="store.scope === 'active' && readOnly"
                  class="text-sm font-semibold text-[var(--kds-text-secondary)]"
                >
                  Hanya lihat
                </span>
              </footer>
            </article>
          </div>
        </template>

        <template v-else-if="store.scope === 'history'">
          <div
            v-if="store.tickets.length === 0"
            data-testid="kds-tickets-empty"
            class="flex flex-1 items-center justify-center p-6 text-center text-base text-[var(--kds-text-secondary)]"
          >
            Belum ada riwayat tiket KDS.
          </div>

          <div
            v-else
            class="grid min-h-0 flex-1 content-start gap-3 overflow-y-auto p-3 md:grid-cols-2 2xl:grid-cols-3"
          >
            <KdsTicketCard
              v-for="ticket in store.tickets"
              :key="ticket.id"
              :ticket="ticket"
              :elapsed-seconds="elapsedFor(ticket)"
              :now-ms="nowMs"
              :can-mutate="store.canMutate"
              :busy="store.isMutating"
              history
              :highlighted="isTicketHighlighted(ticket.id)"
              :dimmed="isTicketDimmed(ticket.id)"
              @action="handleAction"
            />
          </div>
        </template>

        <template v-else>
          <div
            v-if="ui.isNarrow"
            class="flex shrink-0 items-center gap-2 border-b border-[var(--kds-border)] px-3 py-2"
            role="tablist"
            aria-label="Pilih lane KDS"
          >
            <button
              v-for="laneKey in laneTabs"
              :key="laneKey"
              type="button"
              role="tab"
              :aria-selected="laneTab === laneKey"
              :data-testid="`kds-lane-tab-${laneKey}`"
              class="kds-focusable inline-flex min-h-[44px] flex-1 items-center justify-center rounded-lg border text-sm font-bold"
              :class="
                laneTab === laneKey
                  ? 'border-[var(--kds-highlight-text)] bg-[var(--kds-highlight-bg)] text-[var(--kds-text-primary)]'
                  : 'border-[var(--kds-border)] bg-[var(--kds-card)] text-[var(--kds-text-secondary)]'
              "
              @click="laneTab = laneKey"
            >
              {{ LANE_LABELS[laneKey] }} ({{ lanes[laneKey].length }})
            </button>
          </div>

          <div
            v-if="store.tickets.length === 0"
            data-testid="kds-tickets-empty"
            class="flex flex-1 items-center justify-center p-6 text-center text-base text-[var(--kds-text-secondary)]"
          >
            Belum ada tiket aktif untuk stasiun ini.
          </div>

          <div
            v-else-if="ui.isNarrow"
            class="min-h-0 flex-1 overflow-y-auto p-3"
          >
            <div class="space-y-2">
              <p
                v-if="lanes[laneTab].length === 0"
                class="p-4 text-center text-sm text-[var(--kds-text-secondary)]"
              >
                Tidak ada tiket di lane ini.
              </p>
              <KdsTicketCard
                v-for="ticket in lanes[laneTab]"
                :key="ticket.id"
                :ticket="ticket"
                :lane="laneTab"
                :elapsed-seconds="elapsedFor(ticket)"
                :now-ms="nowMs"
                :can-mutate="store.canMutate"
                :busy="store.isMutating"
                :highlighted="isTicketHighlighted(ticket.id)"
                :dimmed="isTicketDimmed(ticket.id)"
                @item-status="handleItemStatus"
                @action="handleAction"
                @ack-void="handleAckVoid"
              />
            </div>
          </div>

          <div
            v-else
            class="grid min-h-0 flex-1 grid-cols-3 gap-3 overflow-hidden p-3"
          >
            <section
              v-for="laneKey in laneTabs"
              :key="laneKey"
              :data-testid="`kds-lane-${laneKey}`"
              class="flex min-h-0 min-w-0 flex-col overflow-hidden rounded-[var(--kds-radius-card)] border border-[var(--kds-border)] bg-[var(--kds-surface)]"
            >
              <header
                class="flex shrink-0 items-center justify-between gap-2 border-b border-[var(--kds-border)] px-3 py-2"
              >
                <h2 class="text-base font-bold text-[var(--kds-text-primary)]">
                  {{ LANE_LABELS[laneKey] }} ({{ lanes[laneKey].length }})
                </h2>
              </header>
              <div class="min-h-0 flex-1 space-y-2 overflow-y-auto p-2">
                <p
                  v-if="lanes[laneKey].length === 0"
                  class="p-3 text-center text-sm text-[var(--kds-text-secondary)]"
                >
                  Tidak ada tiket
                </p>
                <KdsTicketCard
                  v-for="ticket in lanes[laneKey]"
                  :key="ticket.id"
                  :ticket="ticket"
                  :lane="laneKey"
                  :elapsed-seconds="elapsedFor(ticket)"
                  :now-ms="nowMs"
                  :can-mutate="store.canMutate"
                  :busy="store.isMutating"
                  :highlighted="isTicketHighlighted(ticket.id)"
                  :dimmed="isTicketDimmed(ticket.id)"
                  @item-status="handleItemStatus"
                  @action="handleAction"
                  @ack-void="handleAckVoid"
                />
              </div>
            </section>
          </div>
        </template>
      </div>
    </div>

    <template v-if="!ui.isDesktop && ui.sidebarOpen">
      <button
        type="button"
        aria-label="Tutup daftar Total Item Aktif"
        class="fixed inset-0 z-40 cursor-default bg-[var(--kds-overlay)]"
        @click="ui.setSidebarOpen(false)"
      ></button>
      <div class="fixed inset-y-0 left-0 z-50 w-72 max-w-[85vw] shadow-2xl">
        <KdsActiveItemsSidebar
          closable
          :counts="store.allDayCounts"
          :active-key="highlightKey"
          :no-match-message="highlightNoMatchMessage"
          @select="toggleHighlight"
          @close="ui.setSidebarOpen(false)"
        />
      </div>
    </template>

    <div
      v-if="undoTicket"
      data-testid="kds-undo-toast"
      role="status"
      aria-live="polite"
      class="fixed bottom-4 left-1/2 z-50 flex -translate-x-1/2 items-center gap-3 rounded-xl border border-[var(--kds-border)] bg-[var(--kds-surface)] px-4 py-3 shadow-xl"
    >
      <span class="text-sm font-semibold text-[var(--kds-text-primary)]">
        Tiket {{ shortTicketNumber(undoTicket.ticket_number) }} selesai.
      </span>
      <button
        type="button"
        data-testid="kds-undo-btn"
        class="kds-focusable inline-flex min-h-[44px] items-center rounded-lg border border-[var(--kds-highlight-text)] px-3 text-sm font-bold text-[var(--kds-highlight-text)] hover:bg-[var(--kds-highlight-bg)]"
        @click="undoBump"
      >
        Urungkan
      </button>
      <button
        type="button"
        aria-label="Tutup notifikasi"
        class="kds-focusable inline-flex min-h-[44px] min-w-[44px] items-center justify-center rounded-lg text-base font-bold text-[var(--kds-text-secondary)] hover:bg-[var(--kds-card-elevated)]"
        @click="clearUndo"
      >
        ×
      </button>
    </div>
  </div>
</template>
