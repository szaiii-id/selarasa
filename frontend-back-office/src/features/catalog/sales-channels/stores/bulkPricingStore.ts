import { defineStore } from 'pinia';
import { ref } from 'vue';
import { salesChannelApi } from '@/features/catalog/sales-channels/api/salesChannelApi';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import { createIdempotencyKey } from '@/shared/utils/idempotencyKey';
import type { BulkPricingPayload, BulkPricingPreview } from '../types/salesChannel';

const emptyDraft = (): BulkPricingPayload => ({
  scope: 'variants',
  source_ref: 'base',
  markup_type: 'percent',
  markup_value: '0.00',
  rounding_step: 0,
  rounding_mode: 'nearest',
});

/**
 * Bulk pricing draft, simulation snapshot and execution key.
 *
 * The Idempotency-Key belongs to one execution intent: it is created on the
 * first execute of a simulation, reused across retries of that same execute,
 * and dropped when the draft changes or the execution succeeds.
 */
export const useBulkPricingStore = defineStore('bulkPricing', () => {
  const draft = ref<BulkPricingPayload>(emptyDraft());
  const preview = ref<BulkPricingPreview | null>(null);
  const idempotencyKey = ref<string | null>(null);

  const isSimulating = ref<boolean>(false);
  const isExecuting = ref<boolean>(false);
  const errorMessage = ref<string | null>(null);
  const errorStatus = ref<number | null>(null);

  const clearErrors = (): void => {
    errorMessage.value = null;
    errorStatus.value = null;
  };

  /** Any draft change invalidates the preview and its execution key. */
  const setDraft = (patch: Partial<BulkPricingPayload>): void => {
    draft.value = { ...draft.value, ...patch };
    preview.value = null;
    idempotencyKey.value = null;
    clearErrors();
  };

  const simulate = async (channelId: number): Promise<boolean> => {
    isSimulating.value = true;
    clearErrors();

    try {
      const response = await salesChannelApi.simulateBulkPricing(channelId, draft.value);
      preview.value = response.data.data as BulkPricingPreview;
      idempotencyKey.value = null;

      return true;
    } catch (error: unknown) {
      errorStatus.value = isApiError(error) ? error.response?.status ?? null : null;
      errorMessage.value = getErrorMessage(error, 'Failed to simulate bulk pricing.');

      return false;
    } finally {
      isSimulating.value = false;
    }
  };

  const execute = async (channelId: number): Promise<BulkPricingPreview | null> => {
    if (preview.value === null) return null;

    idempotencyKey.value ??= createIdempotencyKey();
    isExecuting.value = true;
    clearErrors();

    try {
      const response = await salesChannelApi.executeBulkPricing(
        channelId,
        draft.value,
        idempotencyKey.value,
      );
      const result = response.data.data as BulkPricingPreview;

      preview.value = result;
      idempotencyKey.value = null;

      return result;
    } catch (error: unknown) {
      const status = isApiError(error) ? error.response?.status : undefined;
      errorStatus.value = status ?? null;
      errorMessage.value =
        status === 409
          ? 'This execution key was already used with different inputs. Simulate again.'
          : getErrorMessage(error, 'Failed to execute bulk pricing.');

      // A key conflict is permanent for this payload; network errors keep it
      // so a retry of the same execution stays idempotent.
      if (status === 409) idempotencyKey.value = null;

      return null;
    } finally {
      isExecuting.value = false;
    }
  };

  const reset = (): void => {
    draft.value = emptyDraft();
    preview.value = null;
    idempotencyKey.value = null;
    clearErrors();
  };

  return {
    draft,
    preview,
    idempotencyKey,
    isSimulating,
    isExecuting,
    errorMessage,
    errorStatus,
    setDraft,
    simulate,
    execute,
    reset,
  };
});
