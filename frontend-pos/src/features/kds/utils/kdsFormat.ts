import type { KdsTicket, KdsTicketItem, KdsTicketStatus } from '@shared/types/kds';

export type KdsLane = 'new' | 'in_progress' | 'ready';

export const ACTIVE_TICKET_STATUSES: KdsTicket['status'][] = [
  'new',
  'in_progress',
  'ready',
];

export const TICKET_STATUS_LABELS: Record<string, string> = {
  new: 'Baru',
  in_progress: 'Diproses',
  ready: 'Siap',
  bumped: 'Selesai',
  cancelled: 'Dibatalkan',
  void_pending_ack: 'Void Perlu Konfirmasi',
};

export const LANE_LABELS: Record<KdsLane, string> = {
  new: 'Baru',
  in_progress: 'Diproses',
  ready: 'Siap',
};

export const ROLE_LABELS: Record<string, string> = {
  kitchen: 'Dapur',
  bar: 'Bar',
  checker: 'Checker',
};

export const formatElapsed = (seconds: number): string => {
  const safe = Math.max(0, Math.floor(seconds));
  const minutes = Math.floor(safe / 60);
  const remaining = safe % 60;
  return `${String(minutes).padStart(2, '0')}:${String(remaining).padStart(2, '0')}`;
};

export type TicketUrgency = 'normal' | 'warning' | 'overdue';

export const SLA_LABELS: Record<TicketUrgency, string> = {
  normal: 'AMAN',
  warning: 'MENDEKATI',
  overdue: 'TERLAMBAT',
};

export const ticketUrgency = (ticket: KdsTicket, elapsedSeconds: number): TicketUrgency => {
  const station = ticket.station;
  if (!station) return 'normal';
  if (elapsedSeconds >= station.overdue_minutes * 60) return 'overdue';
  if (elapsedSeconds >= station.warning_minutes * 60) return 'warning';
  return 'normal';
};

export const isTicketActive = (ticket: KdsTicket): boolean =>
  ACTIVE_TICKET_STATUSES.includes(ticket.status);

export const canRecallTicket = (ticket: KdsTicket, nowMs: number = Date.now()): boolean => {
  if (ticket.status !== 'bumped' || !ticket.bumped_at) return false;
  const windowMinutes = ticket.station?.recall_window_minutes ?? 120;
  const bumpedAt = new Date(ticket.bumped_at).getTime();
  if (Number.isNaN(bumpedAt)) return false;
  return nowMs - bumpedAt <= windowMinutes * 60 * 1000;
};

export const ticketCanBump = (ticket: KdsTicket): boolean => {
  const activeItems = ticket.items.filter((item) => item.status !== 'cancelled');
  if (activeItems.length === 0) return false;
  if (ticketHasPendingVoid(ticket)) return false;
  return activeItems.every((item) => item.status === 'ready');
};

export const pendingVoidItems = (ticket: KdsTicket): KdsTicketItem[] =>
  ticket.items.filter((item) => item.voided_qty > item.acked_void_qty);

export const ticketHasPendingVoid = (ticket: KdsTicket): boolean =>
  ticket.has_void_pending_ack || pendingVoidItems(ticket).length > 0;

/**
 * Aggregate lane for a station ticket. Mirrors the backend rule:
 * all new -> Baru, all ready -> Siap, anything mixed -> Diproses.
 */
export const classifyTicketLane = (ticket: KdsTicket): KdsLane => {
  const activeItems = ticket.items.filter((item) => item.status !== 'cancelled');

  if (activeItems.length === 0) {
    if (ticket.status === 'new' || ticket.status === 'in_progress' || ticket.status === 'ready') {
      return ticket.status;
    }

    return 'new';
  }

  if (activeItems.every((item) => item.status === 'new')) return 'new';
  if (activeItems.every((item) => item.status === 'ready')) return 'ready';

  return 'in_progress';
};

export const ticketIdentity = (ticket: KdsTicket): string =>
  ticket.table_label?.trim() ||
  ticket.guest_label?.trim() ||
  ticket.channel_name?.trim() ||
  'Pesanan Langsung';

export const stationLabel = (ticket: KdsTicket): string =>
  ticket.station?.name?.trim() || 'Tanpa Stasiun';

export const shortTicketNumber = (ticketNumber: string): string => {
  const trimmed = ticketNumber.trim();
  if (trimmed === '') return '—';

  const match = trimmed.match(/(?:^|[-_])(\d{1,4})$/);
  if (match?.[1] !== undefined) {
    return `#${match[1].padStart(4, '0')}`;
  }

  return trimmed;
};

export const ticketDurationSeconds = (ticket: KdsTicket): number => {
  const start = ticket.created_at ? new Date(ticket.created_at).getTime() : Number.NaN;
  const endValue = ticket.bumped_at ?? ticket.cancelled_at;
  const end = endValue ? new Date(endValue).getTime() : Number.NaN;

  if (Number.isNaN(start) || Number.isNaN(end)) return 0;

  return Math.max(0, Math.floor((end - start) / 1000));
};

export const formatTicketTime = (iso: string | null | undefined): string => {
  if (!iso) return '—';
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return '—';

  return date.toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });
};

export const statusLabel = (status: KdsTicketStatus | 'void_pending_ack'): string =>
  TICKET_STATUS_LABELS[status] ?? status;
