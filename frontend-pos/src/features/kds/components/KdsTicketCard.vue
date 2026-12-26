<script setup lang="ts">
import { computed } from 'vue';
import type { KdsTicket, KdsTicketItem } from '@shared/types/kds';
import {
  TICKET_STATUS_LABELS,
  canRecallTicket,
  formatElapsed,
  ticketCanBump,
  ticketUrgency,
} from '../utils/kdsFormat';

const props = defineProps<{
  ticket: KdsTicket;
  elapsedSeconds: number;
  canMutate: boolean;
  history?: boolean;
}>();

const emit = defineEmits<{
  (e: 'item-status', ticket: KdsTicket, item: KdsTicketItem, status: 'in_progress' | 'ready'): void;
  (e: 'action', ticket: KdsTicket, action: 'start_all' | 'ready_all' | 'bump' | 'recall'): void;
  (e: 'ack-void', ticket: KdsTicket, item: KdsTicketItem): void;
}>();

const urgency = computed(() => ticketUrgency(props.ticket, props.elapsedSeconds));
const isActive = computed(() =>
  ['new', 'in_progress', 'ready'].includes(props.ticket.status),
);
const hasNewItems = computed(() =>
  props.ticket.items.some((item) => item.status === 'new'),
);
const hasUnreadyItems = computed(() =>
  props.ticket.items.some(
    (item) => item.status !== 'cancelled' && item.status !== 'ready',
  ),
);
const bumpAllowed = computed(() => ticketCanBump(props.ticket));
const recallAllowed = computed(() => canRecallTicket(props.ticket));
const statusLabel = computed(
  () => TICKET_STATUS_LABELS[props.ticket.status] ?? props.ticket.status,
);

const urgencyClasses = computed(() => {
  if (props.ticket.status === 'bumped') return 'border-emerald-500/30 bg-emerald-500/5';
  if (props.ticket.status === 'cancelled') return 'border-slate-700 bg-slate-900/70 opacity-80';
  if (urgency.value === 'overdue') return 'border-red-500/60 bg-red-950/30';
  if (urgency.value === 'warning') return 'border-amber-400/60 bg-amber-950/20';
  return 'border-slate-700 bg-slate-900/80';
});

const itemPendingVoid = (item: KdsTicketItem): boolean =>
  item.voided_qty > item.acked_void_qty;

const itemStatusLabel = (item: KdsTicketItem): string =>
  TICKET_STATUS_LABELS[item.status] ?? item.status;
</script>

<template>
  <article
    data-testid="kds-ticket-card"
    :data-ticket-id="ticket.id"
    :data-station-id="ticket.station_id"
    :data-ticket-status="ticket.status"
    :data-urgency="urgency"
    class="flex flex-col rounded-2xl border-2 p-4 shadow-lg transition-colors"
    :class="urgencyClasses"
  >
    <header class="flex items-start justify-between gap-2 border-b border-slate-700/70 pb-3">
      <div class="min-w-0">
        <div class="flex flex-wrap items-center gap-2">
          <span
            class="rounded-lg bg-amber-400 px-2 py-0.5 font-mono text-sm font-black text-slate-950"
          >
            {{ ticket.ticket_number }}
          </span>
          <span
            v-if="ticket.round_no !== null && ticket.round_no !== undefined"
            class="rounded-full border border-slate-600 px-2 py-0.5 text-[10px] font-bold uppercase text-slate-300"
          >
            Round {{ ticket.round_no }}
          </span>
          <span
            data-testid="kds-ticket-status"
            class="rounded-full px-2 py-0.5 text-[10px] font-bold uppercase"
            :class="{
              'bg-slate-600 text-slate-100': ticket.status === 'new',
              'bg-sky-500/20 text-sky-300': ticket.status === 'in_progress',
              'bg-emerald-500/20 text-emerald-300': ticket.status === 'ready',
              'bg-slate-700 text-slate-300': ticket.status === 'bumped',
              'bg-red-500/20 text-red-300': ticket.status === 'cancelled',
            }"
          >
            {{ statusLabel }}
          </span>
        </div>
        <p class="mt-2 truncate text-base font-bold text-slate-50">
          {{ ticket.table_label || ticket.guest_label || ticket.source_group_key }}
        </p>
        <p class="truncate text-[11px] text-slate-400">
          {{ ticket.channel_name }}
          <template v-if="ticket.guest_label && ticket.table_label">
            · {{ ticket.guest_label }}
          </template>
          <template v-if="ticket.station">
            · {{ ticket.station.name }}
          </template>
        </p>
      </div>
      <div class="text-right">
        <p
          data-testid="kds-ticket-elapsed"
          class="font-mono text-2xl font-black tabular-nums"
          :class="{
            'text-red-400': urgency === 'overdue',
            'text-amber-300': urgency === 'warning',
            'text-slate-100': urgency === 'normal',
          }"
        >
          {{ formatElapsed(elapsedSeconds) }}
        </p>
        <p v-if="ticket.station" class="text-[10px] text-slate-400">
          SLA {{ ticket.station.warning_minutes }}/{{ ticket.station.overdue_minutes }} m
        </p>
      </div>
    </header>

    <ul class="mt-3 flex-1 space-y-2">
      <li
        v-for="item in ticket.items"
        :key="item.id"
        data-testid="kds-ticket-item"
        :data-item-id="item.id"
        :data-item-status="item.status"
        class="rounded-xl border border-slate-700/80 bg-slate-950/40 p-3"
      >
        <div class="flex items-start justify-between gap-2">
          <div class="min-w-0">
            <p class="text-sm font-bold text-slate-50">
              <span class="mr-1 font-mono text-amber-300">{{ item.quantity }}×</span>
              {{ item.product_name }}
            </p>
            <p v-if="item.variant_name" class="text-xs text-slate-400">
              {{ item.variant_name }}
            </p>
            <div v-if="item.modifiers.length > 0" class="mt-1 flex flex-wrap gap-1">
              <span
                v-for="(modifier, index) in item.modifiers"
                :key="`${item.id}-mod-${index}`"
                class="rounded-full bg-amber-400/15 px-2 py-0.5 text-[10px] font-semibold text-amber-200"
              >
                {{ modifier.quantity }}× {{ modifier.name }}
              </span>
            </div>
            <p
              v-if="item.notes"
              data-testid="kds-item-notes"
              class="mt-1 whitespace-pre-wrap rounded-lg border border-amber-400/30 bg-amber-400/10 px-2 py-1 text-xs font-semibold text-amber-100"
            >
              Catatan: {{ item.notes }}
            </p>
          </div>
          <span
            class="shrink-0 rounded-full px-2 py-0.5 text-[10px] font-bold uppercase"
            :class="{
              'bg-slate-600 text-slate-100': item.status === 'new',
              'bg-sky-500/20 text-sky-300': item.status === 'in_progress',
              'bg-emerald-500/20 text-emerald-300': item.status === 'ready',
              'bg-red-500/20 text-red-300': item.status === 'cancelled',
            }"
          >
            {{ itemStatusLabel(item) }}
          </span>
        </div>

        <div
          v-if="item.voided_qty > 0"
          data-testid="kds-item-void"
          class="mt-2 rounded-lg border border-red-500/30 bg-red-500/10 p-2 text-[11px] text-red-200"
        >
          <p class="font-bold">
            Dibatalkan {{ item.voided_qty }} dari {{ item.quantity }} porsi
            <span v-if="item.acked_void_qty > 0"> · diterima {{ item.acked_void_qty }}</span>
          </p>
          <p v-if="item.last_void_reason">{{ item.last_void_reason }}</p>
          <p v-if="item.last_void_by_name" class="text-[10px] text-red-300/80">
            oleh {{ item.last_void_by_name }}
          </p>
          <button
            v-if="itemPendingVoid(item) && canMutate && isActive"
            type="button"
            data-testid="kds-ack-void"
            class="mt-2 rounded-lg bg-red-500 px-3 py-1.5 text-xs font-bold text-white disabled:opacity-50"
            @click="emit('ack-void', ticket, item)"
          >
            Terima Void
          </button>
          <p
            v-else-if="itemPendingVoid(item)"
            class="mt-1 text-[10px] font-semibold text-amber-200"
          >
            Menunggu konfirmasi dapur
          </p>
        </div>

        <div
          v-if="isActive && canMutate && item.status !== 'cancelled' && item.status !== 'ready'"
          class="mt-2 flex flex-wrap gap-1.5"
        >
          <button
            v-if="item.status === 'new'"
            type="button"
            data-testid="kds-item-start-btn"
            class="rounded-lg border border-sky-400/40 px-2.5 py-1.5 text-[11px] font-bold text-sky-200 hover:bg-sky-500/10"
            @click="emit('item-status', ticket, item, 'in_progress')"
          >
            Mulai
          </button>
          <button
            type="button"
            data-testid="kds-item-ready-btn"
            class="rounded-lg bg-emerald-500 px-2.5 py-1.5 text-[11px] font-bold text-slate-950 hover:bg-emerald-400"
            @click="emit('item-status', ticket, item, 'ready')"
          >
            Siap
          </button>
        </div>
      </li>
    </ul>

    <footer class="mt-3 flex flex-wrap items-center gap-2 border-t border-slate-700/70 pt-3">
      <template v-if="isActive && canMutate">
        <button
          v-if="hasNewItems"
          type="button"
          data-testid="kds-ticket-start-all-btn"
          class="rounded-xl border border-sky-400/40 px-3 py-2 text-xs font-bold text-sky-200 hover:bg-sky-500/10 disabled:opacity-40"
          @click="emit('action', ticket, 'start_all')"
        >
          Mulai Semua
        </button>
        <button
          v-if="hasUnreadyItems"
          type="button"
          data-testid="kds-ticket-ready-all-btn"
          class="rounded-xl border border-emerald-400/40 px-3 py-2 text-xs font-bold text-emerald-200 hover:bg-emerald-500/10"
          @click="emit('action', ticket, 'ready_all')"
        >
          Siap Semua
        </button>
        <button
          type="button"
          data-testid="kds-ticket-bump-btn"
          class="ml-auto rounded-xl bg-amber-400 px-4 py-2 text-xs font-black text-slate-950 hover:bg-amber-300 disabled:cursor-not-allowed disabled:opacity-40"
          :disabled="!bumpAllowed"
          :title="
            !bumpAllowed
              ? ticket.has_void_pending_ack
                ? 'Terima void terlebih dahulu'
                : 'Semua item harus Siap'
              : 'Selesaikan tiket'
          "
          @click="emit('action', ticket, 'bump')"
        >
          Bump
        </button>
      </template>

      <template v-else-if="history && ticket.status === 'bumped'">
        <button
          v-if="canMutate && recallAllowed"
          type="button"
          data-testid="kds-ticket-recall-btn"
          class="rounded-xl border border-sky-400/50 px-3 py-2 text-xs font-bold text-sky-200 hover:bg-sky-500/10"
          @click="emit('action', ticket, 'recall')"
        >
          Recall
        </button>
        <span v-else-if="ticket.status === 'bumped'" class="text-[11px] text-slate-400">
          {{ canMutate ? 'Recall window sudah lewat' : 'Mode baca saja' }}
        </span>
      </template>

      <span
        v-else-if="!canMutate && isActive"
        data-testid="kds-readonly-note"
        class="ml-auto text-[11px] font-semibold text-slate-400"
      >
        Hanya lihat
      </span>
    </footer>
  </article>
</template>
