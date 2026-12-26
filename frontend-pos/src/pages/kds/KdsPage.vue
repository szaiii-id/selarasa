<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useKdsStore } from '@/features/kds/stores/kdsStore';
import KdsTicketCard from '@/features/kds/components/KdsTicketCard.vue';
import { playKdsChime, unlockKdsAudio } from '@/features/kds/utils/kdsAudio';
import {
  ROLE_LABELS,
  TICKET_STATUS_LABELS,
  formatElapsed,
} from '@/features/kds/utils/kdsFormat';
import type { KdsExpoGroup, KdsTicket, KdsTicketItem } from '@shared/types/kds';

interface WakeLockSentinelLike {
  released?: boolean;
  release(): Promise<void>;
  addEventListener?: (type: string, listener: () => void) => void;
}

const store = useKdsStore();

const nowMs = ref(Date.now());
const syncLocalAt = ref(Date.now());
const audioUnlocked = ref(false);
const wakeLockActive = ref(false);

let tickTimer: ReturnType<typeof setInterval> | null = null;
let pollTimer: ReturnType<typeof setInterval> | null = null;
let wakeLockSentinel: WakeLockSentinelLike | null = null;
let pollInFlight = false;
let trackingReady = false;
const knownTicketIds = new Set<number>();

const readOnly = computed(() => !store.canMutate);
const isInitialLoading = computed(
  () => store.isLoading && store.tickets.length === 0 && store.expoGroups.length === 0,
);

const lastSyncedLabel = computed(() => {
  if (!store.lastSyncedAt) return '—';
  const date = new Date(store.lastSyncedAt);
  if (Number.isNaN(date.getTime())) return '—';
  return date.toLocaleTimeString('id-ID', {
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
  });
});

const stationOptions = computed(() => store.productionStations);
const selectedStationValue = computed(() => store.selectedStationId ?? '');

const elapsedFor = (ticket: KdsTicket): number => {
  const extra = Math.max(0, Math.floor((nowMs.value - syncLocalAt.value) / 1000));
  return ticket.elapsed_seconds + extra;
};

const groupStatusLabel = (status: string): string =>
  TICKET_STATUS_LABELS[status] ?? status;

const groupStationSummary = (group: KdsExpoGroup): string =>
  group.stations
    .map((station) => `${station.station_name ?? `#${station.station_id}`} (${station.ready_count}/${station.item_count})`)
    .join(' · ');

const groupCanBump = (group: KdsExpoGroup): boolean => {
  if (group.overall_status !== 'ready' || group.has_void_pending_ack) return false;
  if (group.tickets.length === 0) return true;
  return group.tickets.every((ticket) => {
    if (ticket.has_void_pending_ack) return false;
    const activeItems = (ticket.items ?? []).filter((item) => item.status !== 'cancelled');
    if (activeItems.length === 0) return ticket.status === 'ready';
    return ticket.status === 'ready' && activeItems.every((item) => item.status === 'ready');
  });
};

const resetTracking = (): void => {
  trackingReady = false;
  knownTicketIds.clear();
};

const detectNewTickets = (): void => {
  const currentIds = new Set(store.tickets.map((ticket) => ticket.id));

  if (!trackingReady) {
    knownTicketIds.clear();
    for (const id of currentIds) knownTicketIds.add(id);
    trackingReady = true;
    return;
  }

  const newTickets = store.tickets.filter(
    (ticket) =>
      currentIds.has(ticket.id) &&
      !knownTicketIds.has(ticket.id) &&
      (ticket.station?.sound_enabled ?? false),
  );

  knownTicketIds.clear();
  for (const id of currentIds) knownTicketIds.add(id);

  if (newTickets.length > 0 && store.scope === 'active') {
    void playKdsChime();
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
  resetTracking();
  await syncNow({ reset: true });
};

const onViewChange = async (next: 'board' | 'expo'): Promise<void> => {
  if (store.view === next) return;
  store.setView(next);
  resetTracking();
  await syncNow({ reset: true });
};

const onScopeChange = async (next: 'active' | 'history'): Promise<void> => {
  if (store.scope === next) return;
  store.setScope(next);
  resetTracking();
  await syncNow({ reset: true });
};

const retry = async (): Promise<void> => {
  store.clearFeedback();
  resetTracking();
  await syncNow({ reset: true });
};

const enableAudio = async (): Promise<void> => {
  audioUnlocked.value = await unlockKdsAudio();
};

const onUserGesture = (): void => {
  if (!audioUnlocked.value) {
    void unlockKdsAudio().then((ok) => {
      if (ok) audioUnlocked.value = true;
    });
  }
};

const requestWakeLock = async (): Promise<void> => {
  if (typeof navigator === 'undefined' || document.hidden) return;
  const wakeLock = (
    navigator as unknown as {
      wakeLock?: { request(type: 'screen'): Promise<WakeLockSentinelLike> };
    }
  ).wakeLock;
  if (!wakeLock) return;
  try {
    wakeLockSentinel = await wakeLock.request('screen');
    wakeLockActive.value = !wakeLockSentinel.released;
    if (typeof wakeLockSentinel.addEventListener === 'function') {
      wakeLockSentinel.addEventListener('release', () => {
        wakeLockActive.value = false;
      });
    }
  } catch {
    wakeLockActive.value = false;
  }
};

const releaseWakeLock = async (): Promise<void> => {
  try {
    if (wakeLockSentinel && !wakeLockSentinel.released) {
      await wakeLockSentinel.release();
    }
  } catch {
    // Ignore release failures on unload.
  }
  wakeLockSentinel = null;
  wakeLockActive.value = false;
};

const onVisibilityChange = (): void => {
  if (document.hidden) {
    void releaseWakeLock();
    return;
  }
  void requestWakeLock();
  void poll();
};

const handleItemStatus = async (
  ticket: KdsTicket,
  item: KdsTicketItem,
  status: 'in_progress' | 'ready',
): Promise<void> => {
  await store.updateItemStatus(ticket, item, status);
  detectNewTickets();
};

const handleAction = async (
  ticket: KdsTicket,
  action: 'start_all' | 'ready_all' | 'bump' | 'recall',
): Promise<void> => {
  await store.ticketAction(ticket, action);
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
  // Unlock audio on the click bubble (after the target handler) so the first
  // kiosk tap is never lost to a synchronous layout change.
  window.addEventListener('click', onUserGesture);
  void requestWakeLock();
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
  document.removeEventListener('visibilitychange', onVisibilityChange);
  window.removeEventListener('click', onUserGesture);
  void releaseWakeLock();
});
</script>

<template>
  <div class="flex flex-col gap-4 p-4 lg:p-6" data-testid="kds-page">
    <section
      class="flex flex-col gap-4 rounded-3xl border border-slate-800 bg-slate-900/80 p-4 shadow-xl"
    >
      <div class="flex flex-wrap items-end justify-between gap-3">
        <div class="flex flex-wrap items-end gap-3">
          <label class="block">
            <span class="mb-1 block text-[10px] font-bold uppercase tracking-widest text-slate-400">
              Stasiun
            </span>
            <select
              :value="selectedStationValue"
              data-testid="kds-station-select"
              class="min-w-44 rounded-xl border border-slate-700 bg-slate-950 px-3 py-2 text-sm font-semibold text-slate-100 outline-none focus-visible:ring-2 focus-visible:ring-amber-400"
              @change="onStationChange"
            >
              <option value="">Semua Stasiun</option>
              <option
                v-for="station in stationOptions"
                :key="station.id"
                :value="station.id"
              >
                {{ station.name }} · {{ ROLE_LABELS[station.role] ?? station.role }}
              </option>
            </select>
          </label>

          <div
            class="flex rounded-xl border border-slate-700 bg-slate-950 p-1"
            role="group"
            aria-label="Mode tampilan KDS"
          >
            <button
              type="button"
              data-testid="kds-view-board"
              class="rounded-lg px-3 py-1.5 text-xs font-bold transition-colors"
              :class="
                store.view === 'board'
                  ? 'bg-amber-400 text-slate-950'
                  : 'text-slate-300 hover:bg-slate-800'
              "
              @click="onViewChange('board')"
            >
              Papan Stasiun
            </button>
            <button
              type="button"
              data-testid="kds-view-expo"
              class="rounded-lg px-3 py-1.5 text-xs font-bold transition-colors"
              :class="
                store.view === 'expo'
                  ? 'bg-amber-400 text-slate-950'
                  : 'text-slate-300 hover:bg-slate-800'
              "
              @click="onViewChange('expo')"
            >
              Expo
            </button>
          </div>

          <div
            class="flex rounded-xl border border-slate-700 bg-slate-950 p-1"
            role="group"
            aria-label="Cakupan tiket KDS"
          >
            <button
              type="button"
              data-testid="kds-scope-active"
              class="rounded-lg px-3 py-1.5 text-xs font-bold transition-colors"
              :class="
                store.scope === 'active'
                  ? 'bg-sky-500 text-slate-950'
                  : 'text-slate-300 hover:bg-slate-800'
              "
              @click="onScopeChange('active')"
            >
              Aktif
            </button>
            <button
              type="button"
              data-testid="kds-scope-history"
              class="rounded-lg px-3 py-1.5 text-xs font-bold transition-colors"
              :class="
                store.scope === 'history'
                  ? 'bg-sky-500 text-slate-950'
                  : 'text-slate-300 hover:bg-slate-800'
              "
              @click="onScopeChange('history')"
            >
              Riwayat
            </button>
          </div>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <span
            data-testid="kds-sync-status"
            class="rounded-full border border-slate-700 bg-slate-950 px-3 py-1.5 text-[11px] font-semibold text-slate-300"
          >
            <span
              class="mr-1.5 inline-block h-2 w-2 rounded-full align-middle"
              :class="store.isSyncing ? 'animate-pulse bg-amber-400' : 'bg-emerald-400'"
            ></span>
            Sinkron {{ lastSyncedLabel }}
          </span>
          <span
            data-testid="kds-wakelock-status"
            class="rounded-full border border-slate-700 bg-slate-950 px-3 py-1.5 text-[11px] font-semibold"
            :class="wakeLockActive ? 'text-emerald-300' : 'text-slate-400'"
          >
            {{ wakeLockActive ? 'Layar Tetap Nyala' : 'Wake Lock Off' }}
          </span>
          <button
            type="button"
            data-testid="kds-audio-btn"
            class="inline-flex w-32 items-center justify-center rounded-xl border border-amber-400/40 px-3 py-1.5 text-xs font-bold text-amber-200 hover:bg-amber-400/10"
            @click="enableAudio"
          >
            {{ audioUnlocked ? 'Suara Aktif' : 'Aktifkan Suara' }}
          </button>
          <button
            type="button"
            data-testid="kds-refresh-btn"
            class="rounded-xl border border-slate-700 px-3 py-1.5 text-xs font-bold text-slate-200 hover:bg-slate-800"
            :disabled="store.isSyncing"
            @click="retry"
          >
            Muat Ulang
          </button>
        </div>
      </div>

      <p
        v-if="readOnly"
        data-testid="kds-readonly-banner"
        class="rounded-2xl border border-sky-400/30 bg-sky-500/10 p-3 text-xs font-semibold text-sky-200"
      >
        Mode baca saja — hanya Admin, Manager, dan Kitchen yang dapat mengubah status atau
        mengonfirmasi void tiket. Anda tetap dapat memantau antrean dan riwayat.
      </p>

      <p
        v-if="store.errorMessage"
        role="alert"
        data-testid="kds-error"
        class="flex flex-wrap items-center justify-between gap-2 rounded-2xl border border-red-500/40 bg-red-500/10 p-3 text-xs font-semibold text-red-200"
      >
        <span>{{ store.errorMessage }}</span>
        <button
          type="button"
          data-testid="kds-error-retry-btn"
          class="rounded-lg border border-red-400/40 px-2.5 py-1 font-bold hover:bg-red-500/20"
          @click="retry"
        >
          Coba Lagi
        </button>
      </p>

      <section
        data-testid="kds-all-day-counts"
        class="rounded-2xl border border-slate-800 bg-slate-950/60 p-3"
        aria-label="All-Day Count"
      >
        <div class="mb-2 flex items-center justify-between gap-2">
          <h2 class="text-[11px] font-bold uppercase tracking-[0.18em] text-amber-300">
            All-Day Count
          </h2>
          <span class="text-[10px] text-slate-400">
            Total item aktif (new + diproses) seluruh outlet
          </span>
        </div>
        <p
          v-if="store.allDayCounts.length === 0"
          data-testid="kds-all-day-empty"
          class="text-xs text-slate-400"
        >
          Belum ada item aktif.
        </p>
        <div v-else class="flex flex-wrap gap-2">
          <div
            v-for="count in store.allDayCounts"
            :key="`${count.product_name}-${count.variant_name ?? ''}`"
            data-testid="kds-all-day-item"
            class="flex items-center gap-2 rounded-xl border border-slate-700 bg-slate-900 px-3 py-1.5 text-xs"
          >
            <span class="font-semibold text-slate-100">
              {{ count.product_name }}
              <span v-if="count.variant_name" class="text-slate-400">
                · {{ count.variant_name }}
              </span>
            </span>
            <span
              class="rounded-lg bg-amber-400 px-2 py-0.5 font-mono text-sm font-black text-slate-950"
            >
              {{ count.active_qty }}
            </span>
          </div>
        </div>
      </section>
    </section>

    <div
      v-if="isInitialLoading"
      data-testid="kds-loading"
      class="flex items-center justify-center gap-3 rounded-3xl border border-slate-800 bg-slate-900/60 py-16 text-sm font-semibold text-slate-300"
    >
      <span class="h-5 w-5 animate-spin rounded-full border-2 border-amber-400 border-t-transparent"></span>
      Memuat tiket KDS...
    </div>

    <template v-else-if="store.view === 'expo'">
      <div
        v-if="store.expoGroups.length === 0"
        data-testid="kds-expo-empty"
        class="rounded-3xl border border-dashed border-slate-700 bg-slate-900/50 py-16 text-center text-sm text-slate-400"
      >
        Belum ada grup tiket untuk ditampilkan.
      </div>

      <div v-else class="grid grid-cols-1 gap-4 lg:grid-cols-2 2xl:grid-cols-3">
        <article
          v-for="group in store.expoGroups"
          :key="group.source_group_key"
          data-testid="kds-expo-group"
          :data-group-key="group.source_group_key"
          class="flex flex-col gap-3 rounded-2xl border-2 p-4 shadow-lg"
          :class="{
            'border-amber-400/60 bg-amber-950/20': group.overall_status === 'void_pending_ack',
            'border-red-500/50 bg-red-950/20': group.overall_status === 'new',
            'border-sky-500/50 bg-sky-950/20':
              group.overall_status === 'in_progress' || group.overall_status === 'ready',
            'border-slate-700 bg-slate-900/80':
              group.overall_status === 'bumped' || group.overall_status === 'cancelled',
          }"
        >
          <header class="flex items-start justify-between gap-2 border-b border-slate-700/70 pb-3">
            <div class="min-w-0">
              <p class="truncate text-base font-black text-slate-50">
                {{ group.table_label || group.guest_label || group.source_group_key }}
              </p>
              <p class="truncate text-[11px] text-slate-400">
                {{ group.channel_name }}
                <template v-if="group.latest_ticket_number">
                  · {{ group.latest_ticket_number }}
                </template>
                <template v-if="group.round_no !== null"> · Round {{ group.round_no }}</template>
              </p>
              <p class="mt-1 text-[11px] text-slate-300">
                {{ groupStationSummary(group) }}
              </p>
            </div>
            <span
              data-testid="kds-expo-status"
              class="shrink-0 rounded-full px-2.5 py-1 text-[10px] font-black uppercase"
              :class="{
                'bg-red-500/20 text-red-200': group.overall_status === 'new',
                'bg-sky-500/20 text-sky-200':
                  group.overall_status === 'in_progress' || group.overall_status === 'ready',
                'bg-amber-400/20 text-amber-200': group.overall_status === 'void_pending_ack',
                'bg-slate-700 text-slate-300':
                  group.overall_status === 'bumped' || group.overall_status === 'cancelled',
              }"
            >
              {{ groupStatusLabel(group.overall_status) }}
            </span>
          </header>

          <ul class="space-y-2">
            <li
              v-for="ticket in group.tickets"
              :key="ticket.id"
              data-testid="kds-expo-ticket"
              class="rounded-xl border border-slate-700/80 bg-slate-950/50 p-3"
            >
              <div class="flex items-center justify-between gap-2">
                <span class="font-mono text-xs font-bold text-amber-300">
                  {{ ticket.ticket_number }}
                </span>
                <span class="text-[10px] font-bold uppercase text-slate-400">
                  {{ ticket.station?.name ?? `Stasiun #${ticket.station_id}` }} ·
                  {{ groupStatusLabel(ticket.status) }}
                </span>
              </div>
              <p class="mt-1 text-xs text-slate-300">
                {{ ticket.items.length }} item ·
                {{ ticket.items.filter((item) => item.status === 'ready').length }} siap
                · {{ formatElapsed(elapsedFor(ticket)) }}
                <span v-if="ticket.has_void_pending_ack" class="font-bold text-amber-300">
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
              class="rounded-xl bg-amber-400 px-4 py-2 text-xs font-black text-slate-950 hover:bg-amber-300 disabled:cursor-not-allowed disabled:opacity-40"
              :disabled="!groupCanBump(group) || store.isMutating"
              :title="groupCanBump(group) ? 'Bump semua tiket grup' : 'Semua tiket harus siap'"
              @click="handleBumpGroup(group)"
            >
              Bump Semua
            </button>
            <span v-else-if="store.scope === 'active' && readOnly" class="text-[11px] text-slate-400">
              Hanya lihat
            </span>
          </footer>
        </article>
      </div>
    </template>

    <template v-else>
      <div
        v-if="store.tickets.length === 0"
        data-testid="kds-tickets-empty"
        class="rounded-3xl border border-dashed border-slate-700 bg-slate-900/50 py-16 text-center text-sm text-slate-400"
      >
        {{
          store.scope === 'history'
            ? 'Belum ada riwayat tiket KDS.'
            : 'Belum ada tiket aktif untuk stasiun ini.'
        }}
      </div>

      <div v-else class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4">
        <KdsTicketCard
          v-for="ticket in store.tickets"
          :key="ticket.id"
          :ticket="ticket"
          :elapsed-seconds="elapsedFor(ticket)"
          :can-mutate="store.canMutate"
          :history="store.scope === 'history'"
          @item-status="handleItemStatus"
          @action="handleAction"
          @ack-void="handleAckVoid"
        />
      </div>
    </template>
  </div>
</template>
