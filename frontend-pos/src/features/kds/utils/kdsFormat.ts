import type { KdsTicket } from '@shared/types/kds';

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
  void_pending_ack: 'Void Menunggu',
};

export const ROLE_LABELS: Record<string, string> = {
  kitchen: 'Kitchen',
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

export const ticketUrgency = (ticket: KdsTicket, elapsedSeconds: number): TicketUrgency => {
  const station = ticket.station;
  if (!station) return 'normal';
  if (elapsedSeconds >= station.overdue_minutes * 60) return 'overdue';
  if (elapsedSeconds >= station.warning_minutes * 60) return 'warning';
  return 'normal';
};

export const isTicketActive = (ticket: KdsTicket): boolean =>
  ACTIVE_TICKET_STATUSES.includes(ticket.status);

export const canRecallTicket = (ticket: KdsTicket): boolean => {
  if (ticket.status !== 'bumped' || !ticket.bumped_at) return false;
  const windowMinutes = ticket.station?.recall_window_minutes ?? 120;
  const bumpedAt = new Date(ticket.bumped_at).getTime();
  if (Number.isNaN(bumpedAt)) return false;
  return Date.now() - bumpedAt <= windowMinutes * 60 * 1000;
};

export const ticketCanBump = (ticket: KdsTicket): boolean => {
  const activeItems = ticket.items.filter((item) => item.status !== 'cancelled');
  if (activeItems.length === 0) return false;
  if (ticket.has_void_pending_ack) return false;
  return activeItems.every((item) => item.status === 'ready');
};
