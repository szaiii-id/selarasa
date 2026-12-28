<script setup lang="ts">
import { computed } from 'vue';
import type { KdsTicket, KdsTicketItem } from '@shared/types/kds';
import {
  LANE_LABELS,
  SLA_LABELS,
  canRecallTicket,
  classifyTicketLane,
  formatElapsed,
  formatTicketTime,
  isTicketActive,
  pendingVoidItems,
  shortTicketNumber,
  stationLabel,
  statusLabel as formatStatusLabel,
  ticketCanBump,
  ticketDurationSeconds,
  ticketHasPendingVoid,
  ticketIdentity,
  ticketUrgency,
  type KdsLane,
} from '../utils/kdsFormat';

const props = defineProps<{
  ticket: KdsTicket;
  elapsedSeconds: number;
  nowMs?: number;
  canMutate: boolean;
  busy?: boolean;
  history?: boolean;
  lane?: KdsLane;
  highlighted?: boolean;
  dimmed?: boolean;
}>();

const emit = defineEmits<{
  (e: 'item-status', ticket: KdsTicket, item: KdsTicketItem, status: 'in_progress' | 'ready'): void;
  (e: 'action', ticket: KdsTicket, action: 'start_all' | 'ready_all' | 'bump' | 'recall'): void;
  (e: 'ack-void', ticket: KdsTicket, item: KdsTicketItem): void;
}>();

const urgency = computed(() => ticketUrgency(props.ticket, props.elapsedSeconds));
const isActive = computed(() => isTicketActive(props.ticket));
const lane = computed<KdsLane>(() => props.lane ?? classifyTicketLane(props.ticket));
const hasPendingVoid = computed(() => ticketHasPendingVoid(props.ticket));
const pendingItems = computed(() => pendingVoidItems(props.ticket));
const statusLabel = computed(() => formatStatusLabel(props.ticket.status));
const identity = computed(() => ticketIdentity(props.ticket));
const ticketNumberShort = computed(() => shortTicketNumber(props.ticket.ticket_number));
const isSelfOrder = computed<boolean>(() =>
  Boolean((props.ticket as KdsTicket & { is_self_order?: boolean }).is_self_order),
);
const stationName = computed(() => stationLabel(props.ticket));
const elapsedText = computed(() => formatElapsed(props.elapsedSeconds));
const historyDuration = computed(() => formatElapsed(ticketDurationSeconds(props.ticket)));
const historyEndedAt = computed(() =>
  formatTicketTime(props.ticket.bumped_at ?? props.ticket.cancelled_at),
);
const recallAllowed = computed(() =>
  canRecallTicket(props.ticket, props.nowMs ?? Date.now()),
);
const bumpAllowed = computed(() => ticketCanBump(props.ticket));

const primaryAction = computed<'start_all' | 'ready_all' | 'bump'>(() => {
  if (lane.value === 'ready') return 'bump';
  if (lane.value === 'new') return 'start_all';

  return 'ready_all';
});

const primaryLabel = computed(() => {
  if (primaryAction.value === 'bump') return 'Selesaikan';
  if (primaryAction.value === 'start_all') return 'Mulai';

  return 'Tandai Siap';
});

const primaryTestId = computed(() => {
  if (primaryAction.value === 'bump') return 'kds-ticket-bump-btn';
  if (primaryAction.value === 'start_all') return 'kds-ticket-start-all-btn';

  return 'kds-ticket-ready-all-btn';
});

const primaryDisabled = computed(() => {
  if (props.busy === true) return true;
  if (primaryAction.value === 'bump') return !bumpAllowed.value;

  return false;
});

const primaryReason = computed(() => {
  if (primaryAction.value !== 'bump' || primaryDisabled.value === false) return null;
  if (hasPendingVoid.value) return 'Konfirmasi void dulu';

  return 'Semua item harus Siap';
});

const stageText = computed(() => {
  if (hasPendingVoid.value) return 'VOID PERLU KONFIRMASI';

  return statusLabel.value;
});

const slaText = computed(() => SLA_LABELS[urgency.value]);

const slaStyle = computed(() => {
  if (urgency.value === 'overdue') {
    return {
      background: 'var(--kds-late-bg)',
      color: 'var(--kds-sla-late-badge-text)',
    };
  }
  if (urgency.value === 'warning') {
    return {
      background: 'var(--kds-warn-bg)',
      color: 'var(--kds-sla-warn-text)',
    };
  }

  return {
    background: 'var(--kds-ok-bg)',
    color: 'var(--kds-sla-ok-text)',
  };
});

const stageStyle = computed(() => {
  if (hasPendingVoid.value) {
    return { color: 'var(--kds-void-text)' };
  }
  if (props.ticket.status === 'ready') {
    return { background: 'var(--kds-ready-bg)', color: 'var(--kds-ready-text)' };
  }
  if (props.ticket.status === 'in_progress') {
    return {
      background: 'var(--kds-info-bg)',
      color: 'var(--kds-info-text)',
    };
  }

  return {
    background: 'var(--kds-card-elevated)',
    color: 'var(--kds-text-secondary)',
  };
});

const cardStyle = computed(() => {
  if (props.history === true) {
    return { borderLeftColor: 'var(--kds-border)' };
  }
  if (urgency.value === 'overdue') {
    return { borderLeftColor: 'var(--kds-sla-late-text)' };
  }
  if (urgency.value === 'warning') {
    return { borderLeftColor: 'var(--kds-sla-warn-text)' };
  }
  if (props.ticket.status === 'ready') {
    return { borderLeftColor: 'var(--kds-ready-text)' };
  }

  return { borderLeftColor: 'var(--kds-border)' };
});

const itemPendingVoid = (item: KdsTicketItem): boolean =>
  item.voided_qty > item.acked_void_qty;

const itemIsFullyVoided = (item: KdsTicketItem): boolean =>
  item.status === 'cancelled' || item.active_qty <= 0;

const itemStatusText = (item: KdsTicketItem): string => {
  if (itemIsFullyVoided(item)) return 'VOID';
  return formatStatusLabel(item.status);
};

const itemCanAdvance = (item: KdsTicketItem): boolean =>
  props.canMutate &&
  isActive.value &&
  !itemIsFullyVoided(item) &&
  item.status !== 'ready';

const itemStart = (item: KdsTicketItem): void => {
  if (!itemCanAdvance(item) || item.status !== 'new') return;
  emit('item-status', props.ticket, item, 'in_progress');
};

const itemReady = (item: KdsTicketItem): void => {
  if (!itemCanAdvance(item)) return;
  emit('item-status', props.ticket, item, 'ready');
};

const ackVoid = (item: KdsTicketItem): void => {
  if (!props.canMutate || !isActive.value || !itemPendingVoid(item)) return;
  emit('ack-void', props.ticket, item);
};

const primary = (): void => {
  if (primaryDisabled.value) return;
  emit('action', props.ticket, primaryAction.value);
};

const recall = (): void => {
  if (!props.canMutate || !recallAllowed.value) return;
  emit('action', props.ticket, 'recall');
};

const roundText = computed(() =>
  props.ticket.round_no === null || props.ticket.round_no === undefined
    ? null
    : `Ronde ${props.ticket.round_no}`,
);

const pendingCount = computed(() => pendingItems.value.length);
</script>

<template>
  <article
    v-if="history"
    data-testid="kds-ticket-card"
    :data-ticket-id="ticket.id"
    :data-station-id="ticket.station_id"
    :data-ticket-status="ticket.status"
    :data-lane="lane"
    :data-urgency="urgency"
    :data-highlighted="highlighted ? 'true' : 'false'"
    class="flex flex-col gap-2 rounded-[var(--kds-radius-card)] border border-l-4 border-[var(--kds-border)] bg-[var(--kds-card)] p-3 transition-opacity"
    :class="[
      highlighted ? 'ring-2 ring-[var(--kds-highlight-text)]' : '',
      dimmed ? 'opacity-45' : '',
    ]"
    :style="cardStyle"
  >
    <div class="flex items-start justify-between gap-3">
      <div class="min-w-0">
        <div class="mb-1 flex flex-wrap items-center gap-2">
          <span
            class="inline-flex items-center rounded-full px-2 py-0.5 text-sm font-bold"
            :style="{
              background:
                ticket.status === 'cancelled' ? 'var(--kds-late-bg)' : 'var(--kds-ready-bg)',
              color:
                ticket.status === 'cancelled'
                  ? 'var(--kds-sla-late-text)'
                  : 'var(--kds-ready-text)',
            }"
          >
            {{ statusLabel }}
          </span>
          <span
            class="text-sm font-bold text-[var(--kds-text-secondary)]"
            :title="ticket.ticket_number"
          >
            {{ ticketNumberShort }}
          </span>
          <span
            v-if="isSelfOrder"
            data-testid="kds-self-order-badge"
            class="inline-flex items-center rounded-full px-2 py-0.5 text-sm font-bold"
            style="background: var(--kds-info-bg); color: var(--kds-info-text)"
          >
            Self Order
          </span>
        </div>
        <p class="kds-identity truncate text-[var(--kds-text-primary)]">{{ identity }}</p>
        <p class="mt-0.5 truncate text-sm text-[var(--kds-text-secondary)]">
          {{ stationName }}
          <template v-if="roundText"> · {{ roundText }}</template>
          · Selesai {{ historyEndedAt }}
        </p>
      </div>
      <div class="shrink-0 text-right">
        <p class="text-sm text-[var(--kds-text-secondary)]">Durasi</p>
        <p class="kds-timer text-[var(--kds-text-primary)]">{{ historyDuration }}</p>
      </div>
    </div>

    <ul class="flex flex-wrap gap-x-3 gap-y-1 text-sm text-[var(--kds-text-secondary)]">
      <li
        v-for="item in ticket.items"
        :key="item.id"
        :class="itemIsFullyVoided(item) ? 'line-through' : ''"
      >
        {{ item.quantity }}× {{ item.product_name }}
        <span v-if="item.notes"> · Catatan: {{ item.notes }}</span>
        <span v-if="itemIsFullyVoided(item)" class="font-bold"> (VOID)</span>
      </li>
    </ul>

    <footer class="flex items-center justify-end gap-2 border-t border-[var(--kds-border)] pt-2">
      <button
        v-if="canMutate && recallAllowed"
        type="button"
        data-testid="kds-ticket-recall-btn"
        class="kds-focusable inline-flex min-h-[48px] items-center justify-center rounded-[var(--kds-radius-control)] border border-[var(--kds-highlight-text)] px-4 text-sm font-bold text-[var(--kds-highlight-text)] hover:bg-[var(--kds-highlight-bg)]"
        @click="recall"
      >
        Panggil Ulang
      </button>
      <span v-else class="text-sm text-[var(--kds-text-secondary)]">
        {{ canMutate ? 'Jendela panggil ulang berakhir' : 'Hanya lihat' }}
      </span>
    </footer>
  </article>

  <article
    v-else
    data-testid="kds-ticket-card"
    :data-ticket-id="ticket.id"
    :data-station-id="ticket.station_id"
    :data-ticket-status="ticket.status"
    :data-lane="lane"
    :data-urgency="urgency"
    :data-highlighted="highlighted ? 'true' : 'false'"
    class="flex flex-col overflow-hidden rounded-[var(--kds-radius-card)] border border-l-4 border-[var(--kds-border)] bg-[var(--kds-card)] transition-opacity"
    :class="[
      highlighted ? 'ring-2 ring-[var(--kds-highlight-text)]' : '',
      dimmed ? 'opacity-45' : '',
      hasPendingVoid ? 'border-[var(--kds-void-border)]' : '',
    ]"
    :style="cardStyle"
  >
    <header
      class="flex items-start justify-between gap-2 border-b border-[var(--kds-border)] px-3 py-2"
      :class="hasPendingVoid ? 'kds-void-stripe' : ''"
    >
      <div class="min-w-0">
        <div class="flex flex-wrap items-center gap-1.5">
          <span
            data-testid="kds-ticket-status"
            class="inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-sm font-bold"
            :style="stageStyle"
          >
            <svg
              v-if="hasPendingVoid"
              class="h-4 w-4 shrink-0"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="2"
              aria-hidden="true"
            >
              <path
                stroke-linecap="round"
                stroke-linejoin="round"
                d="M12 9v4m0 4h.01M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z"
              />
            </svg>
            {{ stageText }}
          </span>
          <span
            v-if="!hasPendingVoid"
            data-testid="kds-ticket-sla"
            class="rounded-full px-2 py-0.5 text-sm font-bold"
            :style="slaStyle"
          >
            {{ slaText }}
          </span>
          <span
            v-if="hasPendingVoid && pendingCount > 1"
            class="text-sm font-bold text-[var(--kds-void-text)]"
          >
            ({{ pendingCount }} item)
          </span>
        </div>
        <p class="mt-1 text-sm text-[var(--kds-text-secondary)]">
          {{ lane === 'new' ? 'Baru' : LANE_LABELS[lane] }}
          <template v-if="roundText"> · {{ roundText }}</template>
        </p>
      </div>
      <div class="shrink-0 text-right">
        <p
          data-testid="kds-ticket-elapsed"
          class="kds-timer"
          :style="{
            color:
              urgency === 'overdue'
                ? 'var(--kds-sla-late-text)'
                : urgency === 'warning'
                  ? 'var(--kds-sla-warn-text)'
                  : 'var(--kds-text-primary)',
          }"
        >
          {{ elapsedText }}
        </p>
        <p class="mt-0.5 text-sm text-[var(--kds-text-secondary)]">
          <template v-if="ticket.station">
            Batas {{ ticket.station.overdue_minutes }} mnt
          </template>
          <template v-else>Tanpa batas</template>
        </p>
      </div>
    </header>

    <div class="flex flex-col gap-2 p-3">
      <div class="min-w-0">
        <p class="kds-identity truncate text-[var(--kds-text-primary)]">{{ identity }}</p>
        <p class="mt-0.5 flex flex-wrap items-center gap-x-1.5 text-sm text-[var(--kds-text-secondary)]">
          <span :title="ticket.ticket_number">{{ ticketNumberShort }}</span>
          <span
            v-if="isSelfOrder"
            data-testid="kds-self-order-badge"
            class="inline-flex items-center rounded-full px-2 py-0.5 text-sm font-bold"
            style="background: var(--kds-info-bg); color: var(--kds-info-text)"
          >
            Self Order
          </span>
          <template v-if="roundText">
            <span>·</span>
            <span>{{ roundText }}</span>
          </template>
          <span>·</span>
          <span>{{ stationName }}</span>
        </p>
      </div>

      <ul class="space-y-2">
        <li
          v-for="item in ticket.items"
          :key="item.id"
          data-testid="kds-ticket-item"
          :data-item-id="item.id"
          :data-item-status="item.status"
          class="rounded-[var(--kds-radius-control)] border border-[var(--kds-border)] bg-[var(--kds-card-elevated)] p-2.5"
          :class="itemIsFullyVoided(item) ? 'opacity-75' : ''"
        >
          <div class="flex items-start justify-between gap-2">
            <div class="min-w-0">
              <p
                class="kds-menu text-[var(--kds-text-primary)]"
                :class="itemIsFullyVoided(item) ? 'line-through' : ''"
              >
                <span class="mr-1 font-bold text-[var(--kds-sla-warn-text)]">
                  {{ item.quantity }}×
                </span>
                {{ item.product_name }}
              </p>
              <p v-if="item.variant_name" class="mt-0.5 text-sm text-[var(--kds-text-secondary)]">
                {{ item.variant_name }}
              </p>
              <div v-if="item.modifiers.length > 0" class="mt-1 flex flex-wrap gap-1">
                <span
                  v-for="(modifier, index) in item.modifiers"
                  :key="`${item.id}-mod-${index}`"
                  class="rounded-full border border-[var(--kds-border)] bg-[var(--kds-card)] px-2 py-0.5 text-sm font-semibold text-[var(--kds-text-secondary)]"
                >
                  {{ modifier.quantity }}× {{ modifier.name }}
                </span>
              </div>
              <p
                v-if="item.notes"
                data-testid="kds-item-notes"
                class="kds-note mt-1.5 whitespace-pre-wrap rounded-lg border border-[var(--kds-sla-warn-text)] px-2 py-1 font-semibold"
                :style="{ background: 'var(--kds-note-bg)', color: 'var(--kds-note-text)' }"
              >
                ! Catatan: {{ item.notes }}
              </p>
            </div>
            <span
              class="shrink-0 rounded-full px-2 py-0.5 text-sm font-bold"
              :style="
                itemIsFullyVoided(item)
                  ? { background: 'var(--kds-late-bg)', color: 'var(--kds-sla-late-text)' }
                  : item.status === 'ready'
                    ? { background: 'var(--kds-ready-bg)', color: 'var(--kds-ready-text)' }
                    : item.status === 'in_progress'
                      ? { background: 'var(--kds-info-bg)', color: 'var(--kds-info-text)' }
                      : {
                          background: 'var(--kds-card)',
                          color: 'var(--kds-text-secondary)',
                        }
              "
            >
              {{ itemStatusText(item) }}
            </span>
          </div>

          <div
            v-if="item.voided_qty > 0"
            data-testid="kds-item-void"
            class="mt-2 rounded-lg border border-[var(--kds-danger-border)] bg-[var(--kds-danger-bg)] p-2 text-sm text-[var(--kds-danger-text)]"
          >
            <p class="font-bold">
              Dibatalkan {{ item.voided_qty }} dari {{ item.quantity }} porsi
              <span v-if="item.acked_void_qty > 0"> · diterima {{ item.acked_void_qty }}</span>
            </p>
            <p v-if="item.last_void_reason">{{ item.last_void_reason }}</p>
            <p v-if="item.last_void_by_name">oleh {{ item.last_void_by_name }}</p>
            <button
              v-if="itemPendingVoid(item) && canMutate && isActive"
              type="button"
              data-testid="kds-ack-void"
              class="kds-focusable mt-2 inline-flex min-h-[44px] items-center justify-center rounded-lg bg-[var(--kds-danger-text)] px-3 text-sm font-bold text-[var(--kds-on-danger)] disabled:opacity-50"
              :disabled="busy"
              @click="ackVoid(item)"
            >
              Terima Void
            </button>
            <p
              v-else-if="itemPendingVoid(item)"
              class="mt-1 text-sm font-semibold text-[var(--kds-sla-warn-text)]"
            >
              Menunggu konfirmasi dapur
            </p>
          </div>

          <div
            v-if="itemCanAdvance(item)"
            class="mt-2 flex flex-wrap gap-2"
          >
            <button
              v-if="item.status === 'new'"
              type="button"
              data-testid="kds-item-start-btn"
              class="kds-focusable inline-flex min-h-[44px] min-w-[44px] items-center justify-center rounded-lg border border-[var(--kds-highlight-text)] px-3 text-sm font-bold text-[var(--kds-highlight-text)] hover:bg-[var(--kds-highlight-bg)] disabled:opacity-50"
              :disabled="busy"
              @click="itemStart(item)"
            >
              Mulai
            </button>
            <button
              v-if="item.status !== 'ready'"
              type="button"
              data-testid="kds-item-ready-btn"
              class="kds-focusable inline-flex min-h-[44px] min-w-[44px] items-center justify-center rounded-lg bg-[var(--kds-ready-text)] px-3 text-sm font-bold text-[var(--kds-on-ready)] hover:brightness-110 disabled:opacity-50"
              :disabled="busy"
              @click="itemReady(item)"
            >
              Siap
            </button>
          </div>
        </li>
      </ul>
    </div>

    <footer class="mt-auto border-t border-[var(--kds-border)] px-3 py-2">
      <template v-if="isActive && canMutate">
        <button
          type="button"
          :data-testid="primaryTestId"
          class="kds-focusable kds-action-primary flex w-full items-center justify-center rounded-[var(--kds-radius-control)] px-4 text-base font-bold"
          :disabled="primaryDisabled"
          :title="primaryReason ?? primaryLabel"
          @click="primary"
        >
          {{ primaryLabel }}
        </button>
        <p
          v-if="primaryReason !== null"
          class="mt-1.5 text-sm font-semibold text-[var(--kds-text-secondary)]"
        >
          {{ primaryReason }}
        </p>
      </template>
      <p
        v-else-if="!canMutate && isActive"
        data-testid="kds-readonly-note"
        class="text-right text-sm font-semibold text-[var(--kds-text-secondary)]"
      >
        Hanya lihat
      </p>
    </footer>
  </article>
</template>
