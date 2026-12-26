import { defineStore } from 'pinia';
import { ref } from 'vue';
import { shiftApi } from '../api/shiftApi';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import type { 
  CashDrawerMovement,
  CashierShift, 
  CashMovementPayload,
  ForceClosePayload,
  MasterShift,
  ReconcilePayload,
  PaymentSetting,
  ReconciliationSetting,
  ShiftReconciliationReport,
  XReport,
} from '../types/shift';

export const useShiftStore = defineStore('shift', () => {
  const shiftHistory = ref<CashierShift[]>([]);
  const masterShifts = ref<MasterShift[]>([]);
  const activeMasterShifts = ref<MasterShift[]>([]);

  const pagination = ref({
    current_page: 1,
    last_page: 1,
    per_page: 15,
    total: 0
  });

  const isLoading = ref<boolean>(false);
  const errorMessage = ref<string | null>(null);
  const errorCode = ref<string | null>(null);
  const validationErrors = ref<Record<string, string[]>>({});

  const cashMovements = ref<CashDrawerMovement[]>([]);
  const xReport = ref<XReport | null>(null);
  const zReport = ref<ShiftReconciliationReport | null>(null);
  const reconciliationSetting = ref<ReconciliationSetting | null>(null);
  const paymentSetting = ref<PaymentSetting | null>(null);
  const isReportLoading = ref<boolean>(false);
  const reportError = ref<string | null>(null);

  const clearError = (field: string) => {
    if (validationErrors.value[field]) {
      const updatedErrors = { ...validationErrors.value };
      delete updatedErrors[field];
      validationErrors.value = updatedErrors;
    }
    errorMessage.value = null;
  };

  const handleError = (error: unknown, defaultMessage: string) => {
    if (isApiError(error)) {
      const status = error.response?.status;
      const data = error.response?.data as { message?: string; errors?: Record<string, string[]>; code?: string } | undefined;
      errorCode.value = data?.code ?? null;

      if (status === 422) {
        validationErrors.value = data?.errors || {};
        errorMessage.value = null;
      } else if (status === 403 || status === 404 || status === 409) {
        errorMessage.value = data?.message || defaultMessage;
        validationErrors.value = {};
      } else if (error.code === 'ECONNABORTED' || error.message?.includes('timeout')) {
        errorMessage.value = 'Slow network connection. Please check your internet and try again.';
      } else {
        errorMessage.value = data?.message || defaultMessage;
      }
      return;
    }

    errorCode.value = null;

    if (error instanceof Error && error.message.includes('timeout')) {
      errorMessage.value = 'Slow network connection. Please check your internet and try again.';
      return;
    }

    if (typeof error === 'object' && error !== null && 'code' in error && (error as { code?: string }).code === 'ECONNABORTED') {
      errorMessage.value = 'Slow network connection. Please check your internet and try again.';
      return;
    }

    errorMessage.value = getErrorMessage(error, defaultMessage);
  };

  let cashierShiftsRequestToken = 0;

  const fetchCashierShifts = async (params: Record<string, unknown> = {}): Promise<boolean> => {
    const requestToken = ++cashierShiftsRequestToken;
    isLoading.value = true;
    errorMessage.value = null;

    try {
      const queryParams = { per_page: pagination.value.per_page, ...params };
      const response = await shiftApi.getCashierShifts(queryParams);

      // Ignore a stale response (for example the initial unfiltered list
      // arriving after a status filter was already applied).
      if (requestToken !== cashierShiftsRequestToken) {
        return true;
      }

      const laravelResponse = response.data;
      shiftHistory.value = laravelResponse.data || [];
      
      pagination.value = {
        current_page: laravelResponse.meta?.current_page || 1,
        last_page: laravelResponse.meta?.last_page || 1,
        per_page: laravelResponse.meta?.per_page || 15,
        total: laravelResponse.meta?.total || 0
      };

      return true;
    } catch (error: unknown) {
      if (requestToken !== cashierShiftsRequestToken) {
        return false;
      }
      handleError(error, 'Failed to fetch cashier shifts history.');
      return false;
    } finally {
      if (requestToken === cashierShiftsRequestToken) {
        isLoading.value = false;
      }
    }
  };

  const forceCloseShift = async (id: number, payload: ForceClosePayload): Promise<boolean> => {
    isLoading.value = true;
    errorMessage.value = null;
    validationErrors.value = {};

    errorCode.value = null;

    try {
      await shiftApi.forceCloseShift(id, payload);
      await fetchCashierShifts({ page: pagination.value.current_page });
      return true;
    } catch (error: unknown) {
      const status = isApiError(error) ? error.response?.status : undefined;
      const code = isApiError(error)
        ? (error.response?.data as { code?: string } | undefined)?.code
        : undefined;

      // Only the two known 409s refresh the list: the shift was closed or
      // changed server-side and the manager must see the new state.
      if (status === 409 && (code === 'shift_not_open' || code === 'version_conflict')) {
        await fetchCashierShifts({ page: pagination.value.current_page });
      }

      handleError(error, 'Failed to force close shift.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const reconcileShift = async (id: number, payload: ReconcilePayload): Promise<boolean> => {
    isLoading.value = true;
    errorMessage.value = null;
    validationErrors.value = {};

    try {
      await shiftApi.reconcileShift(id, payload);
      await fetchCashierShifts({ page: pagination.value.current_page });
      return true;
    } catch (error: unknown) {
      handleError(error, 'Failed to reconcile shift.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const fetchCashMovements = async (shiftId: number): Promise<boolean> => {
    isReportLoading.value = true;
    reportError.value = null;

    try {
      cashMovements.value = (await shiftApi.getCashMovements(shiftId)).data.data;
      return true;
    } catch (error: unknown) {
      reportError.value = getErrorMessage(error, 'Failed to load cash movements.');
      return false;
    } finally {
      isReportLoading.value = false;
    }
  };

  const storeCashMovement = async (shiftId: number, payload: CashMovementPayload): Promise<boolean> => {
    isReportLoading.value = true;
    reportError.value = null;

    try {
      await shiftApi.storeCashMovement(shiftId, payload);
      await fetchCashMovements(shiftId);
      return true;
    } catch (error: unknown) {
      reportError.value = getErrorMessage(error, 'Failed to record the cash movement.');
      return false;
    } finally {
      isReportLoading.value = false;
    }
  };

  const fetchXReport = async (shiftId: number): Promise<boolean> => {
    isReportLoading.value = true;
    reportError.value = null;
    xReport.value = null;

    try {
      xReport.value = (await shiftApi.getXReport(shiftId)).data.data;
      return true;
    } catch (error: unknown) {
      reportError.value = getErrorMessage(error, 'Failed to load the X-Report.');
      return false;
    } finally {
      isReportLoading.value = false;
    }
  };

  const fetchZReport = async (shiftId: number): Promise<boolean> => {
    isReportLoading.value = true;
    reportError.value = null;
    zReport.value = null;

    try {
      zReport.value = (await shiftApi.getZReport(shiftId)).data.data;
      return true;
    } catch (error: unknown) {
      reportError.value = getErrorMessage(error, 'Failed to load the Z-Report.');
      return false;
    } finally {
      isReportLoading.value = false;
    }
  };

  const fetchPaymentSettings = async (): Promise<boolean> => {
    isLoading.value = true;
    errorMessage.value = null;

    try {
      paymentSetting.value = (await shiftApi.getPaymentSettings()).data.data;
      return true;
    } catch (error: unknown) {
      handleError(error, 'Failed to load payment settings.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const updatePaymentSettings = async (payload: Record<string, unknown>): Promise<boolean> => {
    isLoading.value = true;
    errorMessage.value = null;
    validationErrors.value = {};

    try {
      const response = await shiftApi.updatePaymentSettings(payload);
      paymentSetting.value = response.data.data;
      return true;
    } catch (error: unknown) {
      handleError(error, 'Failed to update payment settings.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const fetchReconciliationSettings = async (): Promise<boolean> => {
    isLoading.value = true;
    errorMessage.value = null;

    try {
      reconciliationSetting.value = (await shiftApi.getReconciliationSettings()).data.data;
      return true;
    } catch (error: unknown) {
      handleError(error, 'Failed to load reconciliation settings.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const updateReconciliationSettings = async (
    payload: Partial<ReconciliationSetting> & { expected_version: number },
  ): Promise<boolean> => {
    isLoading.value = true;
    errorMessage.value = null;
    validationErrors.value = {};

    try {
      reconciliationSetting.value = (await shiftApi.updateReconciliationSettings(payload)).data.data;
      return true;
    } catch (error: unknown) {
      handleError(error, 'Failed to update reconciliation settings.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const fetchMasterShifts = async (): Promise<boolean> => {
    isLoading.value = true;
    errorMessage.value = null;

    try {
      const response = await shiftApi.getShifts();
      const payload = response.data?.data ?? response.data;

      masterShifts.value = Array.isArray(payload) ? payload : [];

      return true;
    } catch (error: unknown) {
      handleError(error, 'Failed to fetch master shifts.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const fetchActiveMasterShifts = async (): Promise<boolean> => {
    isLoading.value = true;
    errorMessage.value = null;

    try {
      const response = await shiftApi.getActiveShifts();
      activeMasterShifts.value = response.data?.data || response.data || [];
      return true;
    } catch (error: unknown) {
      handleError(error, 'Failed to fetch active master shifts.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const createMasterShift = async (payload: Partial<MasterShift>): Promise<boolean> => {
    isLoading.value = true;
    errorMessage.value = null;
    validationErrors.value = {};

    try {
      await shiftApi.createShift(payload);
      await fetchMasterShifts();
      return true;
    } catch (error: unknown) {
      handleError(error, 'Failed to create master shift.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const updateMasterShift = async (id: number, payload: Partial<MasterShift>): Promise<boolean> => {
    isLoading.value = true;
    errorMessage.value = null;
    validationErrors.value = {};

    try {
      await shiftApi.updateShift(id, payload);
      await fetchMasterShifts();
      return true;
    } catch (error: unknown) {
      handleError(error, 'Failed to update master shift.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const deleteMasterShift = async (id: number): Promise<boolean> => {
    isLoading.value = true;
    errorMessage.value = null;

    try {
      await shiftApi.deleteShift(id);
      await fetchMasterShifts();
      return true;
    } catch (error: unknown) {
      handleError(error, 'Failed to delete master shift.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  return {
    shiftHistory,
    masterShifts,
    activeMasterShifts,
    pagination,
    isLoading,
    errorMessage,
    errorCode,
    validationErrors,
    clearError,
    cashMovements,
    xReport,
    zReport,
    reconciliationSetting,
    paymentSetting,
    isReportLoading,
    reportError,
    fetchCashierShifts,
    forceCloseShift,
    reconcileShift,
    fetchCashMovements,
    storeCashMovement,
    fetchXReport,
    fetchZReport,
    fetchReconciliationSettings,
    updateReconciliationSettings,
    fetchPaymentSettings,
    updatePaymentSettings,
    fetchMasterShifts,
    fetchActiveMasterShifts,
    createMasterShift,
    updateMasterShift,
    deleteMasterShift
  };
});