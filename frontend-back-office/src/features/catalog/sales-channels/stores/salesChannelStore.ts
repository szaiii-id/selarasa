import { defineStore } from 'pinia';
import { ref } from 'vue';
import { salesChannelApi } from '@/features/catalog/sales-channels/api/salesChannelApi';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import type {
  OutletSalesChannel,
  OutletSalesChannelPayload,
  SalesChannel,
  SalesChannelFilters,
  SalesChannelPagination,
  SalesChannelPayload,
  SalesChannelUpdatePayload,
} from '../types/salesChannel';

const CONFLICT_FALLBACK =
  'This sales channel was changed elsewhere. Reload the latest data and try again.';

/**
 * Sales channel state: master list plus the current outlet's configuration.
 * Errors are split into field errors (422) and a general message
 * (409 / network), like the other catalog stores.
 */
export const useSalesChannelStore = defineStore('salesChannel', () => {
  // ==========================================
  // STATE
  // ==========================================
  const channels = ref<SalesChannel[]>([]);
  const currentChannel = ref<SalesChannel | null>(null);
  const outletSetting = ref<OutletSalesChannel | null>(null);
  /** Channel the outlet setting belongs to, so a late response cannot leak. */
  const outletSettingChannelId = ref<number | null>(null);

  const isLoading = ref<boolean>(false);
  const pendingRequests = ref<number>(0);

  const beginRequest = (): void => {
    pendingRequests.value += 1;
    isLoading.value = true;
  };

  const endRequest = (): void => {
    pendingRequests.value = Math.max(0, pendingRequests.value - 1);
    isLoading.value = pendingRequests.value > 0;
  };

  const errorMessage = ref<string | null>(null);
  const errorStatus = ref<number | null>(null);
  const validationErrors = ref<Record<string, string[]>>({});

  const pagination = ref<SalesChannelPagination>({
    current_page: 1,
    last_page: 1,
    per_page: 15,
    total: 0,
  });

  // ==========================================
  // HELPERS
  // ==========================================
  const clearErrors = (): void => {
    errorMessage.value = null;
    errorStatus.value = null;
    validationErrors.value = {};
  };

  const handleError = (error: unknown, fallback: string): void => {
    if (isApiError(error) && error.response?.status === 422) {
      validationErrors.value =
        (error.response.data as { errors?: Record<string, string[]> })?.errors ?? {};
      return;
    }

    const status = isApiError(error) ? error.response?.status : undefined;
    errorStatus.value = status ?? null;
    errorMessage.value =
      status === 409 ? getErrorMessage(error, CONFLICT_FALLBACK) : getErrorMessage(error, fallback);
  };

  // ==========================================
  // CHANNELS
  // ==========================================
  const fetchChannels = async (filters: SalesChannelFilters = {}): Promise<void> => {
    beginRequest();
    clearErrors();

    try {
      const response = await salesChannelApi.getChannels(filters);
      channels.value = response.data.data;

      if (response.data.meta) {
        pagination.value = {
          current_page: response.data.meta.current_page,
          last_page: response.data.meta.last_page,
          per_page: response.data.meta.per_page,
          total: response.data.meta.total,
        };
      }
    } catch (error: unknown) {
      handleError(error, 'Failed to fetch sales channels.');
    } finally {
      endRequest();
    }
  };

  const fetchChannel = async (id: number): Promise<void> => {
    beginRequest();
    clearErrors();
    // Never show a previous channel's name while the new one is loading.
    currentChannel.value = null;

    try {
      const response = await salesChannelApi.getChannel(id);
      currentChannel.value = response.data.data as SalesChannel;
    } catch (error: unknown) {
      handleError(error, 'Failed to fetch the sales channel.');
    } finally {
      endRequest();
    }
  };

  const createChannel = async (payload: SalesChannelPayload): Promise<boolean> => {
    beginRequest();
    clearErrors();

    try {
      await salesChannelApi.createChannel(payload);
      return true;
    } catch (error: unknown) {
      handleError(error, 'Failed to create the sales channel.');
      return false;
    } finally {
      endRequest();
    }
  };

  const updateChannel = async (
    id: number,
    payload: SalesChannelUpdatePayload,
  ): Promise<SalesChannel | null> => {
    beginRequest();
    clearErrors();

    try {
      const response = await salesChannelApi.updateChannel(id, payload);
      const updated = response.data.data as SalesChannel;
      const index = channels.value.findIndex((channel) => channel.id === id);

      if (index !== -1) {
        channels.value[index] = updated;
      }

      return updated;
    } catch (error: unknown) {
      handleError(error, 'Failed to update the sales channel.');
      return null;
    } finally {
      endRequest();
    }
  };

  const deleteChannel = async (id: number): Promise<boolean> => {
    beginRequest();
    clearErrors();

    try {
      await salesChannelApi.deleteChannel(id);
      channels.value = channels.value.filter((channel) => channel.id !== id);
      return true;
    } catch (error: unknown) {
      handleError(error, 'Failed to delete the sales channel.');
      return false;
    } finally {
      endRequest();
    }
  };

  // ==========================================
  // OUTLET SETTINGS
  // ==========================================
  const fetchOutletSetting = async (channelId: number): Promise<void> => {
    beginRequest();
    clearErrors();
    outletSetting.value = null;
    outletSettingChannelId.value = channelId;

    try {
      const response = await salesChannelApi.getOutletSetting(channelId);

      // A faster second click may have requested another channel meanwhile.
      if (outletSettingChannelId.value === channelId) {
        outletSetting.value = response.data.data as OutletSalesChannel;
      }
    } catch (error: unknown) {
      if (outletSettingChannelId.value !== channelId) return;

      if (isApiError(error) && error.response?.status === 404) {
        // No row yet: the form starts from version 0 and creates it on save.
        errorStatus.value = 404;
        return;
      }

      handleError(error, 'Failed to fetch the outlet configuration.');
    } finally {
      endRequest();
    }
  };

  const updateOutletSetting = async (
    channelId: number,
    payload: OutletSalesChannelPayload,
  ): Promise<OutletSalesChannel | null> => {
    beginRequest();
    clearErrors();

    try {
      const response = await salesChannelApi.updateOutletSetting(channelId, payload);
      outletSetting.value = response.data.data as OutletSalesChannel;
      return outletSetting.value;
    } catch (error: unknown) {
      handleError(error, 'Failed to update the outlet configuration.');
      return null;
    } finally {
      endRequest();
    }
  };

  return {
    channels,
    currentChannel,
    outletSetting,
    outletSettingChannelId,
    pagination,
    isLoading,
    errorMessage,
    errorStatus,
    validationErrors,
    clearErrors,
    fetchChannels,
    fetchChannel,
    createChannel,
    updateChannel,
    deleteChannel,
    fetchOutletSetting,
    updateOutletSetting,
  };
});
