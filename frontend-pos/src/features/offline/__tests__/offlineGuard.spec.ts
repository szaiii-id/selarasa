import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { useAuthStore } from '@/shared/stores/authStore';
import { useShiftStore } from '@/features/shift/stores/shiftStore';
import { useOfflineStore } from '@/features/offline/stores/offlineStore';
import { authApi } from '@/shared/api/authApi';
import { shiftApi } from '@/features/shift/api/shiftApi';
import type { OfflineOutboxOrder } from '@/features/offline/types';
import type { CashierShift } from '@/features/shift/types/shift';

vi.mock('@/router', () => ({
  default: { replace: vi.fn() },
}));

vi.mock('@/shared/api/authApi', () => ({
  authApi: {
    logout: vi.fn(),
    getUser: vi.fn(),
    ensureCsrfCookie: vi.fn(),
    refreshCsrfCookie: vi.fn(),
    login: vi.fn(),
  },
}));

vi.mock('@/features/shift/api/shiftApi', () => ({
  shiftApi: {
    getCurrentPosShift: vi.fn(),
    startPosShift: vi.fn(),
    closePosShift: vi.fn(),
    handoverPosShift: vi.fn(),
    getActiveMasterShifts: vi.fn(),
    getActiveCashiers: vi.fn(),
    getZReport: vi.fn(),
  },
}));

const outboxOrder = (): OfflineOutboxOrder => ({
  client_order_uuid: '11111111-1111-4111-8111-111111111111',
  offline_ref_number: 'OFF-POS1-20261226-0001',
  cashier_shift_id: 1,
  cashier_user_id: 'cashier',
  channel_id: 1,
  tax_config: {
    tax_rate_percent: '0.00',
    service_charge_rate_percent: '0.00',
    tax_inclusive: false,
    service_charge_taxable: true,
  },
  rounding_mode: 'none',
  device_occurred_at: '2026-12-26T10:00:00.000Z',
  occurred_at: '2026-12-26T10:00:00.000Z',
  catalog_version: 'v1',
  customer_note: null,
  subtotal_amount: '25000.00',
  service_charge_amount: '0.00',
  item_tax_amount: '0.00',
  service_charge_tax_amount: '0.00',
  tax_amount: '0.00',
  rounding_amount: '0.00',
  grand_total: '25000.00',
  items: [],
  payments: [
    {
      payment_method: 'cash',
      amount: '25000.00',
      cash_received: '25000.00',
      reference_number: null,
      issuer_label: null,
      card_last4: null,
    },
  ],
  status: 'pending',
  local_seq: 1,
  created_at: '2026-12-26T10:00:00.000Z',
  last_attempt_at: null,
  last_error: null,
  sync_attempts: 0,
  channel_name: 'Dine In',
  channel_code: 'dine_in',
  tax_inclusive: false,
});

const shift = (): CashierShift => ({
  id: 1,
  outlet_id: 1,
  user_id: 'cashier',
  shift_id: 1,
  opening_balance: '500000.00',
  closing_balance: null,
  expected_balance: null,
  variance: null,
  status: 'open',
  version: 0,
  reconciliation_status: 'open',
  notes: null,
  started_at: '2026-12-26T08:00:00+00:00',
  ended_at: null,
});

beforeEach(() => {
  setActivePinia(createPinia());
  vi.clearAllMocks();
});

describe('offline outbox safety guards', () => {
  it('blocks logout while outbox has pending orders and opens the guard modal state', async () => {
    const offline = useOfflineStore();
    const auth = useAuthStore();
    offline.outbox = [outboxOrder()];

    await auth.logout();

    expect(authApi.logout).not.toHaveBeenCalled();
    expect(offline.guardState?.action).toContain('Logout');
    expect(offline.guardState?.pendingCount).toBe(1);
  });

  it('blocks close shift, handover and start shift while outbox has pending orders', async () => {
    const offline = useOfflineStore();
    const shiftStore = useShiftStore();
    shiftStore.currentShift = shift();
    offline.outbox = [outboxOrder()];

    const closed = await shiftStore.closeShift({
      expected_version: 0,
      closing_balance: '500000.00',
      pin_code: '123456',
    });
    expect(closed).toBe(false);
    expect(shiftApi.closePosShift).not.toHaveBeenCalled();
    expect(offline.guardState?.action).toContain('Tutup Shift');

    offline.closeGuard();
    const handover = await shiftStore.handoverShift({
      to_user_id: 'cashier-2',
      to_user_pin: '123456',
      pin_code: '123456',
      amount_counted: '500000.00',
    });
    expect(handover).toBe(false);
    expect(shiftApi.handoverPosShift).not.toHaveBeenCalled();
    expect(offline.guardState?.action).toContain('Handover');

    offline.closeGuard();
    const started = await shiftStore.startShift({
      shift_id: 1,
      opening_balance: 500000,
      pin_code: '123456',
    });
    expect(started).toBe(false);
    expect(shiftApi.startPosShift).not.toHaveBeenCalled();
    expect(offline.guardState?.action).toContain('Mulai Shift');
  });

  it('allows logout when the outbox is empty', async () => {
    const offline = useOfflineStore();
    const auth = useAuthStore();
    vi.mocked(authApi.logout).mockResolvedValue({} as never);
    offline.outbox = [];

    await auth.logout();

    expect(authApi.logout).toHaveBeenCalledTimes(1);
    expect(offline.guardState).toBeNull();
  });
});
