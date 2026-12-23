import { defineStore } from 'pinia';
import { ref } from 'vue';
import { diningApi } from '@/features/dining/api/diningApi';
import { newIdempotencyKey } from '@shared/utils/idempotencyKey';
import { getErrorMessage } from '@shared/utils/getErrorMessage';

interface DiningArea {
  id: number;
  name: string;
  is_active: boolean;
  version: number;
  tables?: DiningTable[];
}

interface DiningTable {
  id: number;
  dining_area_id: number;
  code: string;
  name: string;
  capacity: number;
  is_active: boolean;
  version: number;
}

interface DiningSetting {
  outlet_id: number;
  enforce_stock_soft_check: boolean;
  require_pin_for_reprint: boolean;
  allow_hold_without_table: boolean;
  version: number;
}

/**
 * Back Office dining monitoring: master data, open bills, audit and settings.
 */
export const useDiningStore = defineStore('dining', () => {
  const areas = ref<DiningArea[]>([]);
  const tables = ref<DiningTable[]>([]);
  const bills = ref<Record<string, unknown>[]>([]);
  const events = ref<Record<string, unknown>[]>([]);
  const setting = ref<DiningSetting | null>(null);
  const meta = ref({ current_page: 1, last_page: 1, per_page: 15, total: 0 });

  const isLoading = ref(false);
  const errorMessage = ref<string | null>(null);

  const run = async <T>(action: () => Promise<T>, fallback: string, onSuccess?: (value: T) => void): Promise<boolean> => {
    isLoading.value = true;
    errorMessage.value = null;

    try {
      const value = await action();
      onSuccess?.(value);
      return true;
    } catch (error: unknown) {
      errorMessage.value = getErrorMessage(error, fallback);
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const loadMaster = async (): Promise<void> => {
    await run(async () => Promise.all([diningApi.areas(), diningApi.tables()]), 'Gagal memuat area & meja.', ([areaResponse, tableResponse]) => {
      areas.value = (areaResponse.data as { data: DiningArea[] }).data;
      tables.value = (tableResponse.data as { data: DiningTable[] }).data;
    });
  };

  const createArea = async (name: string): Promise<boolean> => run(
    () => diningApi.createArea({ name }),
    'Gagal membuat area.',
    () => void loadMaster(),
  );

  const updateArea = async (area: DiningArea, payload: Record<string, unknown>): Promise<boolean> => run(
    () => diningApi.updateArea(area.id, { expected_version: area.version, ...payload }),
    'Gagal mengubah area.',
    () => void loadMaster(),
  );

  const createTable = async (payload: Record<string, unknown>): Promise<boolean> => run(
    () => diningApi.createTable(payload),
    'Gagal membuat meja.',
    () => void loadMaster(),
  );

  const updateTable = async (table: DiningTable, payload: Record<string, unknown>): Promise<boolean> => run(
    () => diningApi.updateTable(table.id, { expected_version: table.version, ...payload }),
    'Gagal mengubah meja.',
    () => void loadMaster(),
  );

  const loadBills = async (params: Record<string, unknown> = {}): Promise<void> => {
    await run(() => diningApi.bills(params), 'Gagal memuat tagihan terbuka.', (response) => {
      bills.value = (response.data as { data: Record<string, unknown>[] }).data;
      const pagination = (response.data as { meta?: { current_page: number; last_page: number; per_page: number; total: number } }).meta;
      if (pagination) meta.value = pagination;
    });
  };

  const loadEvents = async (params: Record<string, unknown> = {}): Promise<void> => {
    await run(() => diningApi.events(params), 'Gagal memuat audit event.', (response) => {
      events.value = (response.data as { data: Record<string, unknown>[] }).data;
    });
  };

  const forceCancel = async (id: number, expectedVersion: number, reason: string): Promise<boolean> => run(
    () => diningApi.forceCancel(id, { expected_version: expectedVersion, reason }, newIdempotencyKey()),
    'Gagal membatalkan tagihan.',
    () => void loadBills(),
  );

  const loadSettings = async (): Promise<void> => {
    await run(() => diningApi.settings(), 'Gagal memuat pengaturan.', (response) => {
      setting.value = (response.data as { data: DiningSetting }).data;
    });
  };

  const updateSettings = async (payload: Record<string, unknown>): Promise<boolean> => {
    if (!setting.value) return false;

    return run(
      () => diningApi.updateSettings({ expected_version: setting.value?.version ?? 0, ...payload }),
      'Gagal menyimpan pengaturan.',
      (response) => {
        setting.value = (response.data as { data: DiningSetting }).data;
      },
    );
  };

  return {
    areas,
    tables,
    bills,
    events,
    setting,
    meta,
    isLoading,
    errorMessage,
    loadMaster,
    createArea,
    updateArea,
    createTable,
    updateTable,
    loadBills,
    loadEvents,
    forceCancel,
    loadSettings,
    updateSettings,
  };
});
