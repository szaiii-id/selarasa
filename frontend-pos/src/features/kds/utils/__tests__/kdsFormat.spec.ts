import { describe, expect, it } from 'vitest';
import type { KdsTicket, KdsTicketItem } from '@shared/types/kds';
import {
  SLA_LABELS,
  canRecallTicket,
  classifyTicketLane,
  shortTicketNumber,
  stationLabel,
  ticketCanBump,
  ticketDurationSeconds,
  ticketHasPendingVoid,
  ticketIdentity,
  ticketUrgency,
} from '../kdsFormat';

const station = {
  id: 1,
  code: 'kitchen',
  name: 'Dapur Utama',
  role: 'kitchen' as const,
  warning_minutes: 10,
  overdue_minutes: 15,
  recall_window_minutes: 120,
  sound_enabled: true,
};

const item = (overrides: Partial<KdsTicketItem> = {}): KdsTicketItem => ({
  id: 1,
  kds_ticket_id: 1,
  open_bill_item_id: null,
  order_item_id: null,
  product_name: 'Latte',
  variant_name: null,
  modifiers: [],
  quantity: 1,
  voided_qty: 0,
  acked_void_qty: 0,
  active_qty: 1,
  notes: null,
  status: 'new',
  started_at: null,
  ready_at: null,
  last_void_reason: null,
  last_void_by_name: null,
  last_void_at: null,
  ...overrides,
});

const ticket = (overrides: Partial<KdsTicket> = {}): KdsTicket => ({
  id: 1,
  outlet_id: 1,
  station_id: 1,
  station,
  source_type: 'open_bill_round',
  source_group_key: 'open_bill:1:r:1',
  open_bill_id: 1,
  order_id: null,
  round_no: 1,
  ticket_number: 'BILL-OUTLET-01-20261227-0001',
  table_label: null,
  guest_label: null,
  channel_name: 'Dine In',
  status: 'new',
  recalled_count: 0,
  started_at: null,
  ready_at: null,
  bumped_at: null,
  cancelled_at: null,
  recalled_at: null,
  bumped_by: null,
  version: 1,
  elapsed_seconds: 15,
  has_void_pending_ack: false,
  items: [item()],
  created_at: '2026-12-27T10:00:00+00:00',
  updated_at: '2026-12-27T10:00:00+00:00',
  ...overrides,
});

describe('kdsFormat', () => {
  it('classifies mixed item states into Diproses and all-ready into Siap', () => {
    expect(classifyTicketLane(ticket({ items: [item({ status: 'new' })] }))).toBe('new');
    expect(
      classifyTicketLane(
        ticket({
          items: [item({ id: 1, status: 'new' }), item({ id: 2, status: 'in_progress' })],
        }),
      ),
    ).toBe('in_progress');
    expect(
      classifyTicketLane(
        ticket({
          items: [
            item({ id: 1, status: 'ready' }),
            item({ id: 2, status: 'cancelled', active_qty: 0 }),
          ],
        }),
      ),
    ).toBe('ready');
  });

  it('derives identity, short ticket number, station label, and history duration from timestamps', () => {
    expect(ticketIdentity(ticket({ table_label: null, guest_label: null, channel_name: 'Takeaway' }))).toBe(
      'Takeaway',
    );
    expect(ticketIdentity(ticket({ table_label: null, guest_label: null, channel_name: '' }))).toBe(
      'Pesanan Langsung',
    );
    expect(shortTicketNumber('BILL-OUTLET-01-20261227-0001')).toBe('#0001');
    expect(shortTicketNumber('KDS-E2E-1234')).toBe('#1234');
    expect(shortTicketNumber('KDS-E2E-ABC')).toBe('KDS-E2E-ABC');
    expect(stationLabel(ticket({ station: null }))).toBe('Tanpa Stasiun');

    const history = ticket({
      status: 'bumped',
      elapsed_seconds: 999999,
      created_at: '2026-12-27T10:00:00+00:00',
      bumped_at: '2026-12-27T10:12:30+00:00',
    });
    expect(ticketDurationSeconds(history)).toBe(750);
  });

  it('keeps station warning/overdue thresholds and labels SLA in Indonesian', () => {
    expect(ticketUrgency(ticket(), 9 * 60)).toBe('normal');
    expect(ticketUrgency(ticket(), 10 * 60)).toBe('warning');
    expect(ticketUrgency(ticket(), 15 * 60)).toBe('overdue');
    expect(ticketUrgency(ticket({ station: null }), 60 * 60)).toBe('normal');
    expect(SLA_LABELS).toEqual({ normal: 'AMAN', warning: 'MENDEKATI', overdue: 'TERLAMBAT' });
  });

  it('uses an explicit now value for the recall window and blocks bump on pending void', () => {
    const bumped = ticket({ status: 'bumped', bumped_at: '2026-12-27T10:00:00+00:00' });
    expect(canRecallTicket(bumped, new Date('2026-12-27T10:30:00+00:00').getTime())).toBe(true);
    expect(canRecallTicket(bumped, new Date('2026-12-27T12:01:00+00:00').getTime())).toBe(false);

    const pendingVoid = ticket({
      status: 'ready',
      has_void_pending_ack: true,
      items: [
        item({
          status: 'ready',
          quantity: 2,
          voided_qty: 1,
          acked_void_qty: 0,
          active_qty: 1,
        }),
      ],
    });
    expect(ticketHasPendingVoid(pendingVoid)).toBe(true);
    expect(ticketCanBump(pendingVoid)).toBe(false);
    expect(ticketCanBump(ticket({ status: 'ready', items: [item({ status: 'ready' })] }))).toBe(true);
  });
});
