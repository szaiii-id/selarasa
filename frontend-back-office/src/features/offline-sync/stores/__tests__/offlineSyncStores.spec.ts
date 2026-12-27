import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { offlineSyncApi } from '../../api/offlineSyncApi';
import { useOfflineSyncStore } from '../offlineSyncStore';
import type {
  OfflinePosDevice,
  OfflineSyncIssue,
} from '../../types/offlineSync';

vi.mock('../../api/offlineSyncApi', () => ({
  offlineSyncApi: {
    listDevices: vi.fn(),
    deactivateDevice: vi.fn(),
    listIssues: vi.fn(),
    retryStockDeduction: vi.fn(),
    resolveIssue: vi.fn(),
  },
}));

const issue = (overrides: Partial<OfflineSyncIssue> = {}): OfflineSyncIssue => ({
  id: 11,
  outlet_id: 1,
  order_id: 21,
  pos_device_id: 3,
  severity: 'needs_review',
  issue_type: 'stock_shortage_deferred',
  status: 'open',
  details: { raw_material_ids: [5] },
  resolved_by: null,
  resolved_at: null,
  resolution_note: null,
  created_at: '2026-12-26T10:00:00+00:00',
  updated_at: '2026-12-26T10:00:00+00:00',
  is_retryable: true,
  order: {
    id: 21,
    order_number: 'ORD-OUTLET-01-20261226-0003',
    client_order_uuid: '11111111-1111-4111-8111-111111111111',
    offline_ref_number: 'OFF-POS1-20261226-0003',
    cashier_shift_id: 1,
    completed_at: '2026-12-26T10:00:00+00:00',
    offline_occurred_at: '2026-12-26T10:00:00+00:00',
    device_occurred_at: '2026-12-26T10:00:00+00:00',
    grand_total: '25000.00',
    rounding_amount: '0.00',
    status: 'completed',
    inventory_deduction_status: 'deferred',
    sync_review_status: 'needs_review',
    catalog_version_snapshot: 'v1',
  },
  device: { id: 3, device_code: 'POS1', label: 'Kasir Depan', is_active: true },
  ...overrides,
});

const device = (): OfflinePosDevice => ({
  id: 3,
  outlet_id: 1,
  device_uuid: '11111111-1111-4111-8111-111111111111',
  device_code: 'POS1',
  label: 'Kasir Depan',
  is_active: true,
  last_catalog_version: 'v1',
  last_seen_at: '2026-12-26T10:00:00+00:00',
  last_synced_at: null,
  deactivated_by: null,
  deactivated_at: null,
  created_at: '2026-12-26T09:00:00+00:00',
});

const actionResponse = (updatedIssue: OfflineSyncIssue) => ({
  message: 'ok',
  data: {
    issue: updatedIssue,
    order: {
      id: 21,
      order_number: 'ORD-OUTLET-01-20261226-0003',
      inventory_deduction_status: 'posted' as const,
      sync_review_status: 'resolved' as const,
    },
    issues: [updatedIssue],
  },
});

beforeEach(() => {
  setActivePinia(createPinia());
  vi.clearAllMocks();
});

describe('offlineSyncStore', () => {
  it('loads issues with filters and exposes open_needs_review', async () => {
    vi.mocked(offlineSyncApi.listIssues).mockResolvedValue({
      data: {
        data: [issue()],
        meta: { current_page: 1, last_page: 1, per_page: 20, total: 1, open_needs_review: 4 },
      },
    } as never);

    const store = useOfflineSyncStore();
    const ok = await store.fetchIssues({ status: 'open', severity: 'needs_review', page: 1, per_page: 20 });

    expect(ok).toBe(true);
    expect(offlineSyncApi.listIssues).toHaveBeenCalledWith({
      status: 'open',
      severity: 'needs_review',
      page: 1,
      per_page: 20,
    });
    expect(store.issues).toHaveLength(1);
    expect(store.openNeedsReview).toBe(4);
    expect(store.errorMessage).toBeNull();
  });

  it('maps outlet_inactive and validation errors', async () => {
    vi.mocked(offlineSyncApi.listIssues).mockRejectedValue({
      response: { status: 409, data: { code: 'outlet_inactive', message: 'Outlet is inactive.' } },
    });
    const store = useOfflineSyncStore();
    expect(await store.fetchIssues()).toBe(false);
    expect(store.errorCode).toBe('outlet_inactive');
    expect(store.errorMessage).toContain('nonaktif');

    vi.mocked(offlineSyncApi.resolveIssue).mockRejectedValue({
      response: { status: 422, data: { errors: { resolution_note: ['Required'] } } },
    });
    const result = await store.resolveIssue(11, 'Catatan');
    expect(result).toBeNull();
    expect(store.validationErrors).toEqual({ resolution_note: ['Required'] });
  });

  it('retries stock deduction and resolves issues with a mandatory note', async () => {
    const resolved = issue({ status: 'resolved', is_retryable: false, resolved_at: '2026-12-26T10:05:00+00:00' });
    vi.mocked(offlineSyncApi.retryStockDeduction).mockResolvedValue({
      data: actionResponse(resolved),
    } as never);
    vi.mocked(offlineSyncApi.resolveIssue).mockResolvedValue({
      data: actionResponse(resolved),
    } as never);

    const store = useOfflineSyncStore();
    const retried = await store.retryStockDeduction(11);
    expect(retried?.data.issue.status).toBe('resolved');
    expect(offlineSyncApi.retryStockDeduction).toHaveBeenCalledWith(11);
    expect(store.notice).toBeTruthy();

    expect(await store.resolveIssue(11, '   ')).toBeNull();
    expect(offlineSyncApi.resolveIssue).not.toHaveBeenCalled();
    expect(store.validationErrors.resolution_note).toBeDefined();

    const resolvedResult = await store.resolveIssue(11, 'Sudah dicek admin');
    expect(resolvedResult).not.toBeNull();
    expect(offlineSyncApi.resolveIssue).toHaveBeenCalledWith(11, {
      resolution_note: 'Sudah dicek admin',
    });
  });

  it('loads devices and deactivates one in place', async () => {
    vi.mocked(offlineSyncApi.listDevices).mockResolvedValue({
      data: { data: [device()] },
    } as never);
    vi.mocked(offlineSyncApi.deactivateDevice).mockResolvedValue({
      data: {
        message: 'ok',
        data: { ...device(), is_active: false, deactivated_at: '2026-12-26T11:00:00+00:00' },
      },
    } as never);

    const store = useOfflineSyncStore();
    expect(await store.fetchDevices()).toBe(true);
    expect(store.devices).toHaveLength(1);

    expect(await store.deactivateDevice(3, 'Hilang')).toBe(true);
    expect(offlineSyncApi.deactivateDevice).toHaveBeenCalledWith(3, { reason: 'Hilang' });
    expect(store.devices[0]?.is_active).toBe(false);
    expect(store.notice).toContain('POS1');
  });
});
