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

  // Invalidates an in-flight simulation when the draft changes.
  let simulateGeneration = 0;

  const clearErrors = (): void => {
    errorMessage.value = null;
    errorStatus.value = null;
  };

  /**
   * Any draft change invalidates the preview and its execution key. Changes
   * are ignored while an execution is in flight so the retry keeps its key.
   */
  const setDraft = (patch: Partial<BulkPricingPayload>): void => {
    if (isExecuting.value) return;

    simulateGeneration++;
    draft.value = { ...draft.value, ...patch };
    preview.value = null;
    idempotencyKey.value = null;
    clearErrors();
  };

  const simulate = async (channelId: number): Promise<boolean> => {
    const generation = ++simulateGeneration;
    isSimulating.value = true;
    clearErrors();

    try {
      const response = await salesChannelApi.simulateBulkPricing(channelId, draft.value);

      // The draft changed while the request was in flight: never show a
      // preview of a payload that is no longer on screen.
      if (generation !== simulateGeneration) return false;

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

    const reason = (draft.value.reason ?? '').trim();

    if (reason === '') {
      errorMessage.value = 'A reason is required for an audited execution.';
      return null;
    }

    idempotencyKey.value ??= createIdempotencyKey();
    isExecuting.value = true;
    clearErrors();

    try {
      const response = await salesChannelApi.executeBulkPricing(
        channelId,
        { ...draft.value, reason },
        idempotencyKey.value,
      );
      const result = response.data.data as BulkPricingPreview;

      // The execution is done: force a fresh simulation before another one,
      // otherwise a second click would mint a new key and apply twice.
      preview.value = null;
      idempotencyKey.value = null;

      return result;
    } catch (error: unknown) {
      const status = isApiError(error) ? error.response?.status : undefined;
      errorStatus.value = status ?? null;
      errorMessage.value =
        status === 409
          ? 'This execution key was already used with different inputs. Simulate again.'
          : getErrorMessage(error, 'Failed to execute bulk pricing.');

      // A key conflict is permanent for this payload; network errors keep the
      // key and preview so a retry of the same execution stays idempotent.
      if (status === 409) {
        idempotencyKey.value = null;
        preview.value = null;
      }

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
