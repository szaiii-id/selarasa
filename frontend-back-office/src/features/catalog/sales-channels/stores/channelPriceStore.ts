import { defineStore } from 'pinia';
import { ref } from 'vue';
import { salesChannelApi } from '@/features/catalog/sales-channels/api/salesChannelApi';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import type {
  ChannelPriceFilters,
  ChannelPriceStatus,
  ChannelVariantPrice,
  SalesChannelPagination,
  VariantChannelPricePayload,
  VariantChannelPriceRow,
} from '../types/salesChannel';

/**
 * One matrix row with its own draft/save/conflict state, so a stale version on
 * one row never discards edits on the others.
 */
export interface VariantRowState {
  row: ChannelVariantPrice;
  draftPrice: string;
  saving: boolean;
  conflict: boolean;
  error: string | null;
}

const MONEY_PATTERN = /^\d+(\.\d{1,2})?$/;

const resolveStatus = (row: ChannelVariantPrice): ChannelPriceStatus => {
  if (!row.outlet_available) return 'unavailable';
  if (row.channel_price === null) return 'channel_price_missing';

  return row.channel_available ? 'available' : 'unavailable';
};

/**
 * Variant price matrix of one channel: list state plus per-row edits.
 */
export const useChannelPriceStore = defineStore('channelPrice', () => {
  const channelId = ref<number | null>(null);
  const variantRows = ref<VariantRowState[]>([]);
  const filters = ref<ChannelPriceFilters>({});

  const isLoading = ref<boolean>(false);
  const errorMessage = ref<string | null>(null);
  const errorStatus = ref<number | null>(null);

  const pagination = ref<SalesChannelPagination>({
    current_page: 1,
    last_page: 1,
    per_page: 15,
    total: 0,
  });

  const clearErrors = (): void => {
    errorMessage.value = null;
    errorStatus.value = null;
  };

  const toRowState = (row: ChannelVariantPrice): VariantRowState => ({
    row,
    draftPrice: row.channel_price ?? '',
    saving: false,
    conflict: false,
    error: null,
  });

  // Only the latest matrix request may commit: a slower earlier response
  // must not replace rows the user is already editing.
  let matrixRequestId = 0;

  const fetchVariantMatrix = async (id: number, nextFilters: ChannelPriceFilters = {}): Promise<void> => {
    const requestId = ++matrixRequestId;
    channelId.value = id;
    filters.value = nextFilters;
    isLoading.value = true;
    clearErrors();

    try {
      const response = await salesChannelApi.getVariantPrices(id, nextFilters);

      if (requestId !== matrixRequestId) return;

      variantRows.value = (response.data.data as ChannelVariantPrice[]).map(toRowState);

      if (response.data.meta) {
        pagination.value = {
          current_page: response.data.meta.current_page,
          last_page: response.data.meta.last_page,
          per_page: response.data.meta.per_page,
          total: response.data.meta.total,
        };
      }
    } catch (error: unknown) {
      if (requestId !== matrixRequestId) return;

      errorStatus.value = isApiError(error) ? error.response?.status ?? null : null;
      errorMessage.value = getErrorMessage(error, 'Failed to fetch channel prices.');
    } finally {
      if (requestId === matrixRequestId) isLoading.value = false;
    }
  };

  const findRow = (variantId: number): VariantRowState | undefined =>
    variantRows.value.find((state) => state.row.product_variant_id === variantId);

  const setDraftPrice = (variantId: number, value: string): void => {
    const state = findRow(variantId);
    if (state === undefined) return;

    state.draftPrice = value;
    state.error = null;
  };

  /**
   * `adoptDraft` is false for availability patches: they never change the
   * price, so an unsaved price edit in the same row must survive.
   */
  const patchRow = (state: VariantRowState, updated: VariantChannelPriceRow, adoptDraft = true): void => {
    state.row = {
      ...state.row,
      channel_price: updated.price,
      channel_available: updated.is_available_on_channel,
      channel_unavailable_reason: updated.unavailable_reason,
      channel_price_version: updated.version,
    };
    state.row.status = resolveStatus(state.row);

    if (adoptDraft) {
      state.draftPrice = updated.price;
    }

    state.conflict = false;
    state.error = null;
  };

  const saveVariantPrice = async (variantId: number): Promise<boolean> => {
    const state = findRow(variantId);
    if (state === undefined || channelId.value === null) return false;

    const price = state.draftPrice.trim();

    if (MONEY_PATTERN.test(price) !== true) {
      state.error = 'Enter a non-negative price with at most two decimals.';
      return false;
    }

    const payload: VariantChannelPricePayload = {
      price,
      expected_version: state.row.channel_price_version ?? 0,
    };

    state.saving = true;
    state.error = null;

    try {
      const response = await salesChannelApi.updateVariantPrice(channelId.value, variantId, payload);

      // The matrix may have been reloaded while the request was in flight:
      // patch the row that exists now, never the orphaned state object.
      const current = findRow(variantId);
      if (current !== undefined) patchRow(current, response.data.data as VariantChannelPriceRow);

      return true;
    } catch (error: unknown) {
      const status = isApiError(error) ? error.response?.status : undefined;
      const current = findRow(variantId) ?? state;

      if (status === 409) {
        current.conflict = true;
        current.error = 'Changed elsewhere. Reload the matrix to get the latest version.';
      } else if (status === 422) {
        const errors = (error as { response?: { data?: { errors?: Record<string, string[]> } } })
          .response?.data?.errors;
        current.error = errors?.price?.[0] ?? 'The price was rejected.';
      } else {
        current.error = getErrorMessage(error, 'Failed to save the price.');
      }

      return false;
    } finally {
      (findRow(variantId) ?? state).saving = false;
    }
  };

  const setVariantAvailability = async (
    variantId: number,
    available: boolean,
    reason: string | null = null,
  ): Promise<boolean> => {
    const state = findRow(variantId);
    const version = state?.row.channel_price_version ?? null;

    if (state === undefined || channelId.value === null || version === null) return false;

    state.saving = true;
    state.error = null;

    try {
      const response = await salesChannelApi.updateVariantAvailability(channelId.value, variantId, {
        is_available_on_channel: available,
        unavailable_reason: available ? null : reason,
        expected_version: version,
      });

      const current = findRow(variantId);
      if (current !== undefined) patchRow(current, response.data.data as VariantChannelPriceRow, false);

      return true;
    } catch (error: unknown) {
      const status = isApiError(error) ? error.response?.status : undefined;
      const current = findRow(variantId) ?? state;

      if (status === 409) {
        current.conflict = true;
        current.error = 'Changed elsewhere. Reload the matrix to get the latest version.';
      } else {
        current.error = getErrorMessage(error, 'Failed to update availability.');
      }

      return false;
    } finally {
      (findRow(variantId) ?? state).saving = false;
    }
  };

  return {
    channelId,
    variantRows,
    filters,
    pagination,
    isLoading,
    errorMessage,
    errorStatus,
    fetchVariantMatrix,
    setDraftPrice,
    saveVariantPrice,
    setVariantAvailability,
  };
});
