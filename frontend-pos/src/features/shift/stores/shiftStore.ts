import { defineStore } from 'pinia';
import { ref, computed } from 'vue';
import { shiftApi } from '@/features/shift/api/shiftApi';
import { useNow } from '@vueuse/core';
import type { 
  CashDrawerMovement,
  CashierShift, 
  CashMovementPayload,
  MasterShift, 
  ReverseCashMovementPayload,
  ShiftReconciliationReport,
  StartShiftPayload, 
  CloseShiftPayload, 
  HandoverShiftPayload, 
  User,
  XReport,
} from '@/features/shift/types/shift';
import type { ReconciliationPolicy } from '@shared/types/shiftReconciliation';
import type { PendingShiftPaymentIntent } from '@shared/types/payment';
import { useOfflineStore } from '@/features/offline/stores/offlineStore';
import { readValidOfflineSession } from '@/features/offline/db/offlineDb';

export const useShiftStore = defineStore('shift', () => {
  const currentShift = ref<CashierShift | null>(null);
  const masterShifts = ref<MasterShift[]>([]);
  const activeCashiers = ref<User[]>([]);
  
  const isLoading = ref<boolean>(false);
  const isCheckingSession = ref<boolean>(true);
  const errorMessage = ref<string | null>(null);
  const errorCode = ref<string | null>(null);
  const validationErrors = ref<Record<string, string[]>>({});
  const pendingPaymentIntents = ref<PendingShiftPaymentIntent[]>([]);
  const partiallyPaidOrders = ref<Array<{ id: number; order_number: string; paid_amount: string; remaining_amount: string; grand_total: string }>>([]);
  const systemMessage = ref<string | null>(null);

  const reconciliationPolicy = ref<ReconciliationPolicy | null>(null);
  const cashMovements = ref<CashDrawerMovement[]>([]);
  const xReport = ref<XReport | null>(null);
  const lastZReport = ref<ShiftReconciliationReport | null>(null);

  const serverTimeOffset = ref<number>(0);
  const localNow = useNow({ interval: 1000 });
  
  const currentTime = computed(() => {
    return new Date(localNow.value.getTime() + serverTimeOffset.value);
  });

  const activeMasterShift = computed(() => {
    if (!currentShift.value) return null;
    return masterShifts.value.find(s => s.id === currentShift.value?.shift_id) 
           || currentShift.value?.shift; 
  });

  const shiftEndDate = computed(() => {
    const endTime = activeMasterShift.value?.end_time;
    const startTime = activeMasterShift.value?.start_time;
    if (!endTime || !startTime) return null;
    
    const [hours, minutes, seconds] = endTime.split(':');
    const date = new Date(currentTime.value.getTime());
    date.setHours(Number(hours), Number(minutes), Number(seconds || 0), 0);
    
    if (endTime <= startTime) {
      const nowTimeStr = currentTime.value.toTimeString().split(' ')[0] || '00:00:00';
      if (nowTimeStr >= startTime) {
        date.setDate(date.getDate() + 1);
      }
    }
    return date;
  });

  const remainingMinutes = computed(() => {
    if (!shiftEndDate.value) return 0;
    const diffMs = shiftEndDate.value.getTime() - currentTime.value.getTime();
    return Math.ceil(diffMs / (1000 * 60)); 
  });

  const isFinishingOvertimeTransaction = ref<boolean>(false);
  const hasUsedGracePeriod = ref<boolean>(false); 

  const shiftStatus = computed<'safe' | 'warning' | 'grace_period' | 'overtime'>(() => {
    if (masterShifts.value.length === 0 && !activeMasterShift.value) return 'safe'; 

    if (isFinishingOvertimeTransaction.value) return 'grace_period';
    if (!shiftEndDate.value || remainingMinutes.value <= 0) return 'overtime';
    if (remainingMinutes.value <= 15) return 'warning';
    
    return 'safe';
  });

  const timeRemainingText = computed(() => {
    if (shiftStatus.value === 'overtime') return 'Shift Ended';
    if (shiftStatus.value === 'grace_period') return 'Grace Period';
    
    if (remainingMinutes.value > 60) {
      const hrs = Math.floor(remainingMinutes.value / 60);
      const mins = remainingMinutes.value % 60;
      return `${hrs}h ${mins}m left`;
    }
    return `${remainingMinutes.value}m left`;
  });

  /**
   * Centralized API error handler to maintain DRY principle.
   */
  const handleApiError = (error: unknown, defaultMessage: string) => {
    if (typeof error === 'object' && error !== null && 'response' in error) {
      const axiosError = error as { response?: { status?: number, data?: { errors?: Record<string, string[]>, message?: string, code?: string, payment_intents?: PendingShiftPaymentIntent[], partially_paid_orders?: Array<{ id: number; order_number: string; paid_amount: string; remaining_amount: string; grand_total: string }> } } };
      const status = axiosError.response?.status;
      const code = axiosError.response?.data?.code ?? null;
      errorCode.value = code;
      if (status === 409 && code === 'pending_payment_intents') {
        pendingPaymentIntents.value = axiosError.response?.data?.payment_intents ?? [];
      }
      if (status === 409 && code === 'shift_has_partially_paid_orders') {
        partiallyPaidOrders.value = axiosError.response?.data?.partially_paid_orders ?? [];
      }
      if (status === 422) {
        validationErrors.value = axiosError.response?.data?.errors || {};
      } else {
        errorMessage.value = axiosError.response?.data?.message || defaultMessage;
      }
    } else {
      errorMessage.value = defaultMessage; 
    }
  };

  const clearErrors = () => {
    errorMessage.value = null;
    errorCode.value = null;
    validationErrors.value = {};
    pendingPaymentIntents.value = [];
    partiallyPaidOrders.value = [];
  };

  const dismissSystemMessage = () => {
    systemMessage.value = null;
  };

  const fetchCurrentShift = async (): Promise<boolean> => {
    isCheckingSession.value = true;
    clearErrors();

    const hasActiveShiftPreviously = currentShift.value !== null;

    try {
      const response = await shiftApi.getCurrentPosShift();
      currentShift.value = response.data.data;
      reconciliationPolicy.value = response.data.reconciliation_policy ?? null;
      systemMessage.value = null;
      return true;
    } catch (error: unknown) {
      const status =
        typeof error === 'object' && error !== null && 'response' in error
          ? (error as { response?: { status?: number } }).response?.status
          : undefined;

      // App-shell offline reload: restore the validated cached shift session.
      if (status === undefined || status >= 500) {
        try {
          const offlineSession = await readValidOfflineSession();
          if (offlineSession?.cashier_shift != null) {
            currentShift.value = offlineSession.cashier_shift;
            systemMessage.value = null;
            return true;
          }
        } catch {
          // fall through
        }
      }

      currentShift.value = null;

      if (status === 404) {
        if (hasActiveShiftPreviously) {
          systemMessage.value =
            'System Alert: Your shift has been force-closed by Management. You will be logged out securely.';
        }
      } else {
        handleApiError(error, 'Failed to verify active shift session.');
      }

      return false;
    } finally {
      isCheckingSession.value = false;
    }
  };

  const fetchMasterShifts = async (outletId?: number): Promise<boolean> => {
    try {
      const response = await shiftApi.getActiveMasterShifts(outletId);
      masterShifts.value = response.data.data;
      return true;
    } catch (error) {
      handleApiError(error, 'Failed to fetch master shifts.');
      return false;
    }
  };

  const fetchActiveCashiers = async (): Promise<boolean> => {
    try {
      const response = await shiftApi.getActiveCashiers();
      activeCashiers.value = response.data.data;
      return true;
    } catch (error) {
      handleApiError(error, 'Failed to fetch active cashiers.');
      return false;
    }
  };

  const startShift = async (payload: StartShiftPayload): Promise<boolean> => {
    const offlineStore = useOfflineStore();
    if (offlineStore.hasUnsyncedOutbox) {
      offlineStore.openGuard('Mulai Shift / Ganti Outlet');
      return false;
    }

    isLoading.value = true;
    clearErrors();
    try {
      const response = await shiftApi.startPosShift(payload);
      currentShift.value = response.data.data;
      systemMessage.value = null;
      hasUsedGracePeriod.value = false; 
      isFinishingOvertimeTransaction.value = false;
      return true;
    } catch (error) {
      handleApiError(error, 'Failed to start shift.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const closeShift = async (payload: CloseShiftPayload): Promise<boolean> => {
    if (!currentShift.value) return false;

    const offlineStore = useOfflineStore();
    if (offlineStore.hasUnsyncedOutbox) {
      offlineStore.openGuard('Tutup Shift');
      return false;
    }

    const shiftId = currentShift.value.id;
    isLoading.value = true;
    clearErrors();
    lastZReport.value = null;
    try {
      await shiftApi.closePosShift(shiftId, payload);
      currentShift.value = null;
      systemMessage.value = null;
      pendingPaymentIntents.value = [];
      partiallyPaidOrders.value = [];
      await fetchZReport(shiftId);
      return true;
    } catch (error) {
      handleApiError(error, 'Failed to close shift.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const fetchCashMovements = async (): Promise<boolean> => {
    clearErrors();
    try {
      const response = await shiftApi.getCashMovements();
      cashMovements.value = response.data.data;
      return true;
    } catch (error) {
      handleApiError(error, 'Failed to load cash drawer movements.');
      return false;
    }
  };

  const recordCashMovement = async (payload: CashMovementPayload): Promise<boolean> => {
    isLoading.value = true;
    clearErrors();
    try {
      await shiftApi.storeCashMovement(payload);
      await fetchCashMovements();
      return true;
    } catch (error) {
      handleApiError(error, 'Failed to record the cash movement.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const reverseCashMovement = async (movementId: number, payload: ReverseCashMovementPayload): Promise<boolean> => {
    isLoading.value = true;
    clearErrors();
    try {
      await shiftApi.reverseCashMovement(movementId, payload);
      await fetchCashMovements();
      return true;
    } catch (error) {
      handleApiError(error, 'Failed to reverse the cash movement.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const fetchXReport = async (approval: { approval_username?: string | null; approval_pin?: string | null } = {}): Promise<boolean> => {
    isLoading.value = true;
    clearErrors();
    xReport.value = null;
    try {
      const response = await shiftApi.getXReport(approval);
      xReport.value = response.data.data;
      return true;
    } catch (error) {
      handleApiError(error, 'Failed to load the X-Report.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const fetchZReport = async (shiftId: number): Promise<boolean> => {
    clearErrors();
    try {
      const response = await shiftApi.getZReport(shiftId);
      lastZReport.value = response.data.data;
      return true;
    } catch (error) {
      handleApiError(error, 'Failed to load the Z-Report.');
      return false;
    }
  };

  const submitClosingNote = async (shiftId: number, note: string): Promise<boolean> => {
    isLoading.value = true;
    clearErrors();
    try {
      await shiftApi.submitClosingNote(shiftId, note);
      await fetchZReport(shiftId);
      return true;
    } catch (error) {
      handleApiError(error, 'Failed to submit the closing note.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const handoverShift = async (payload: HandoverShiftPayload): Promise<boolean> => {
    if (!currentShift.value) return false;

    const offlineStore = useOfflineStore();
    if (offlineStore.hasUnsyncedOutbox) {
      offlineStore.openGuard('Handover Shift');
      return false;
    }

    isLoading.value = true;
    clearErrors();
    try {
      const response = await shiftApi.handoverPosShift(currentShift.value.id, payload);
      currentShift.value = response.data.data;
      systemMessage.value = null;
      hasUsedGracePeriod.value = false; 
      isFinishingOvertimeTransaction.value = false;
      return true;
    } catch (error) {
      handleApiError(error, 'Failed to handover shift.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const endShift = async (): Promise<boolean> => {
    isLoading.value = true;
    try {
      currentShift.value = null;
      systemMessage.value = null;
      return true;
    } catch {
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  return {
    currentShift,
    masterShifts,
    activeCashiers,
    isLoading,
    isCheckingSession,
    errorMessage,
    errorCode,
    validationErrors,
    pendingPaymentIntents,
    partiallyPaidOrders,
    reconciliationPolicy,
    cashMovements,
    xReport,
    lastZReport,
    systemMessage,
    activeMasterShift,
    remainingMinutes,
    shiftStatus,
    timeRemainingText,
    isFinishingOvertimeTransaction,
    hasUsedGracePeriod,
    clearErrors,
    dismissSystemMessage,
    fetchCurrentShift,
    fetchMasterShifts,
    fetchActiveCashiers,
    startShift,
    closeShift,
    handoverShift,
    endShift,
    fetchCashMovements,
    recordCashMovement,
    reverseCashMovement,
    fetchXReport,
    fetchZReport,
    submitClosingNote,
  };
});