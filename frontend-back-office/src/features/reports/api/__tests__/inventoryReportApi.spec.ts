import { beforeEach, describe, expect, it, vi } from 'vitest';
import api from '@/shared/api/axios';
import { inventoryReportApi } from '../inventoryReportApi';

vi.mock('@/shared/api/axios', () => ({
  default: {
    get: vi.fn(),
  },
}));

describe('inventoryReportApi', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('calls the four report endpoints with filters', () => {
    const params = { preset: 'custom' as const, date_from: '2026-12-01', date_to: '2026-12-24' };

    inventoryReportApi.summary(params);
    inventoryReportApi.adjustments({ ...params, direction: 'surplus' as const });
    inventoryReportApi.waste({ ...params, search: 'beras' });
    inventoryReportApi.stockCard({ ...params, raw_material_id: 7, movement_type: 'WASTE_OUT' });

    expect(api.get).toHaveBeenNthCalledWith(1, '/backoffice/reports/inventory/summary', { params });
    expect(api.get).toHaveBeenNthCalledWith(2, '/backoffice/reports/inventory/adjustments', {
      params: { ...params, direction: 'surplus' },
    });
    expect(api.get).toHaveBeenNthCalledWith(3, '/backoffice/reports/inventory/waste', {
      params: { ...params, search: 'beras' },
    });
    expect(api.get).toHaveBeenNthCalledWith(4, '/backoffice/reports/inventory/stock-card', {
      params: { ...params, raw_material_id: 7, movement_type: 'WASTE_OUT' },
    });
  });

  it('exports CSV as blob with the type parameter', () => {
    inventoryReportApi.exportCsv('summary', { preset: 'today', category_id: 2 });

    expect(api.get).toHaveBeenCalledWith('/backoffice/reports/inventory/export', {
      params: { preset: 'today', category_id: 2, type: 'summary' },
      responseType: 'blob',
    });
  });
});
