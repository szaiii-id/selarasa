import { defineStore } from 'pinia';
import { ref } from 'vue';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import { stockOpnameApi } from '../api/stockOpnameApi';
import type {
  StockOpname,
  StockOpnameCreatePayload,
  StockOpnameItemPayload,
  StockOpnameLookupMaterial,
  StockOpnameLookupUnit,
  StockOpnameMeta,
} from '../types/stockOpname';

interface OpnameErrorBody {
  code?: string;
  message?: string;
  errors?: Record<string, string[]>;
}

export const useStockOpnameStore = defineStore('stockOpname', () => {
  const opnames = ref<StockOpname[]>([]);
  const current = ref<StockOpname | null>(null);
  const meta = ref<StockOpnameMeta>({ current_page: 1, last_page: 1, per_page: 15, total: 0 });
  const materials = ref<StockOpnameLookupMaterial[]>([]);
  const units = ref<StockOpnameLookupUnit[]>([]);
  const isLoading = ref(false);
  const isSaving = ref(false);
  const errorMessage = ref<string | null>(null);
  const errorCode = ref<string | null>(null);
  const validationErrors = ref<Record<string, string[]>>({});

  const clearErrors = (): void => {
    errorMessage.value = null;
    errorCode.value = null;
    validationErrors.value = {};
  };

  const handleError = (error: unknown, fallback: string): void => {
    if (isApiError(error)) {
      const data = (error.response?.data ?? {}) as OpnameErrorBody;
      errorCode.value = typeof data.code === 'string' ? data.code : null;
      validationErrors.value = data.errors && !Array.isArray(data.errors) ? (data.errors as Record<string, string[]>) : {};
      errorMessage.value = typeof data.message === 'string' && data.message !== '' ? data.message : getErrorMessage(error, fallback);
      return;
    }

    errorMessage.value = getErrorMessage(error, fallback);
  };

  const fetchList = async (params: Record<string, unknown> = {}): Promise<void> => {
    isLoading.value = true;
    clearErrors();

    try {
      const response = await stockOpnameApi.list(params);
      opnames.value = response.data.data;
      meta.value = response.data.meta;
    } catch (error: unknown) {
      handleError(error, 'Gagal memuat sesi stock opname.');
    } finally {
      isLoading.value = false;
    }
  };

  const fetchDetail = async (id: number): Promise<boolean> => {
    isLoading.value = true;
    clearErrors();

    try {
      const response = await stockOpnameApi.show(id);
      current.value = response.data.data;
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal memuat detail stock opname.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const loadLookups = async (): Promise<void> => {
    try {
      const [materialResponse, unitResponse] = await Promise.all([
        stockOpnameApi.materials({ per_page: 100, is_active: 'true' }),
        stockOpnameApi.units({ all: 'true' }),
      ]);
      materials.value = materialResponse.data.data;
      units.value = unitResponse.data.data;
    } catch {
      // Lookups are optional; the session page still renders existing items.
    }
  };

  const create = async (payload: StockOpnameCreatePayload): Promise<StockOpname | null> => {
    isSaving.value = true;
    clearErrors();

    try {
      const response = await stockOpnameApi.create(payload);
      current.value = response.data.data;
      return response.data.data;
    } catch (error: unknown) {
      handleError(error, 'Gagal membuat sesi stock opname.');
      return null;
    } finally {
      isSaving.value = false;
    }
  };

  const runAction = async (
    action: () => Promise<{ data: { data: StockOpname } }>,
    fallback: string,
  ): Promise<StockOpname | null> => {
    isSaving.value = true;
    clearErrors();

    try {
      const response = await action();
      current.value = response.data.data;
      return response.data.data;
    } catch (error: unknown) {
      handleError(error, fallback);
      return null;
    } finally {
      isSaving.value = false;
    }
  };

  const start = (id: number, version?: number) =>
    runAction(() => stockOpnameApi.start(id, version), 'Gagal memulai stock opname.');

  const refreshSnapshot = (id: number, version?: number) =>
    runAction(() => stockOpnameApi.refreshSnapshot(id, version), 'Gagal me-refresh snapshot.');

  const saveItems = (id: number, version: number, items: StockOpnameItemPayload[]) =>
    runAction(() => stockOpnameApi.updateItems(id, version, items), 'Gagal menyimpan hasil hitung.');

  const submit = (id: number, version?: number) =>
    runAction(() => stockOpnameApi.submit(id, version), 'Gagal submit stock opname.');

  const reject = (id: number, version: number, reason: string) =>
    runAction(() => stockOpnameApi.reject(id, version, reason), 'Gagal menolak stock opname.');

  const cancel = (id: number, version: number, reason: string) =>
    runAction(() => stockOpnameApi.cancel(id, version, reason), 'Gagal membatalkan stock opname.');

  const approve = async (
    id: number,
    version: number,
    idempotencyKey: string,
  ): Promise<{ opname: StockOpname; replayed: boolean } | null> => {
    isSaving.value = true;
    clearErrors();

    try {
      const response = await stockOpnameApi.approve(id, version, idempotencyKey);
      current.value = response.data.data;
      const replayed = response.headers['idempotent-replay'] === 'true';
      return { opname: response.data.data, replayed };
    } catch (error: unknown) {
      handleError(error, 'Gagal menyetujui stock opname.');
      return null;
    } finally {
      isSaving.value = false;
    }
  };

  return {
    opnames,
    current,
    meta,
    materials,
    units,
    isLoading,
    isSaving,
    errorMessage,
    errorCode,
    validationErrors,
    clearErrors,
    fetchList,
    fetchDetail,
    loadLookups,
    create,
    start,
    refreshSnapshot,
    saveItems,
    submit,
    reject,
    cancel,
    approve,
    runAction,
  };
});
