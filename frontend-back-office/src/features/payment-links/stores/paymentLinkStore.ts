import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { paymentLinkApi } from '../api/paymentLinkApi';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import type {
  CreatePaymentLinkPayload,
  PaymentChannelCatalog,
  PaymentLink,
  RemotePaymentMethod,
} from '@shared/types/payment';

export interface PaymentLinkPagination {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface CatalogVariantOption {
  id: number;
  product_id: number;
  product_name: string;
  name: string;
  sku: string;
}

export interface SalesChannelOption {
  id: number;
  code: string;
  name: string;
  is_active: boolean;
  outlet_setting?: { is_active: boolean } | null;
}

const ERROR_MESSAGES: Record<string, string> = {
  outlet_inactive: 'Outlet nonaktif. Link pembayaran hanya dapat dibaca.',
  channel_disabled: 'Channel pembayaran tersebut sedang dinonaktifkan.',
  payment_link_already_paid: 'Link yang sudah lunas tidak dapat dibatalkan atau diterbitkan ulang.',
  payment_link_expired: 'Link sudah kedaluwarsa; terbitkan ulang link baru.',
  payment_link_not_reissuable: 'Hanya link kedaluwarsa yang dapat diterbitkan ulang.',
  active_payment_link_exists: 'Link aktif untuk pesanan ini masih ada.',
  order_not_remote: 'Pesanan tidak berada pada status menunggu pembayaran remote.',
  stock_deduction_still_blocked: 'Stok masih belum mencukupi untuk memposting pengurangan.',
};

export const usePaymentLinkStore = defineStore('paymentLink', () => {
  const links = ref<PaymentLink[]>([]);
  const pagination = ref<PaymentLinkPagination>({
    current_page: 1,
    last_page: 1,
    per_page: 15,
    total: 0,
  });
  const channels = ref<PaymentChannelCatalog | null>(null);
  const selectedLink = ref<PaymentLink | null>(null);
  const latestIssuedLink = ref<PaymentLink | null>(null);
  const formVariants = ref<CatalogVariantOption[]>([]);
  const formSalesChannels = ref<SalesChannelOption[]>([]);

  const isLoading = ref(false);
  const isDetailLoading = ref(false);
  const isSaving = ref(false);
  const errorMessage = ref<string | null>(null);
  const errorCode = ref<string | null>(null);
  const validationErrors = ref<Record<string, string[]>>({});

  const enabledChannels = computed<RemotePaymentMethod[]>(() => {
    const catalog = channels.value;
    if (!catalog) return [];
    const result: RemotePaymentMethod[] = [];
    if (catalog.va.enabled) result.push('va');
    if (catalog.ewallet.enabled) result.push('ewallet');
    if (catalog.card_3ds.enabled) result.push('card_3ds');
    return result;
  });

  const clearFeedback = (): void => {
    errorMessage.value = null;
    errorCode.value = null;
    validationErrors.value = {};
  };

  const handleError = (error: unknown, fallback: string): void => {
    validationErrors.value = {};
    errorCode.value = null;

    if (isApiError(error)) {
      const status = error.response?.status;
      const data = error.response?.data as {
        message?: string;
        code?: string;
        errors?: Record<string, string[]>;
      } | undefined;
      errorCode.value = data?.code ?? null;

      if (status === 422 && data?.errors) {
        validationErrors.value = data.errors;
      }

      const codeMessage = data?.code ? ERROR_MESSAGES[data.code] : undefined;
      errorMessage.value = codeMessage
        ?? (status === 409 && (data?.message ?? '').includes('outlet_inactive')
          ? ERROR_MESSAGES.outlet_inactive
          : data?.message)
        ?? fallback;
      return;
    }

    errorMessage.value = getErrorMessage(error, fallback);
  };

  const loadChannels = async (): Promise<boolean> => {
    try {
      const response = await paymentLinkApi.getChannels();
      channels.value = response.data.data;
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal memuat status channel pembayaran.');
      return false;
    }
  };

  const loadLinks = async (params: Record<string, unknown> = {}): Promise<boolean> => {
    isLoading.value = true;
    clearFeedback();

    try {
      const response = await paymentLinkApi.getLinks({
        per_page: pagination.value.per_page,
        ...params,
      });
      links.value = response.data.data ?? [];
      pagination.value = response.data.meta ?? pagination.value;
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal memuat daftar link pembayaran.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const loadLink = async (id: number): Promise<PaymentLink | null> => {
    isDetailLoading.value = true;
    clearFeedback();

    try {
      const response = await paymentLinkApi.getLink(id);
      selectedLink.value = response.data.data;
      return response.data.data;
    } catch (error: unknown) {
      handleError(error, 'Gagal memuat detail link pembayaran.');
      return null;
    } finally {
      isDetailLoading.value = false;
    }
  };

  const createLink = async (payload: CreatePaymentLinkPayload): Promise<PaymentLink | null> => {
    isSaving.value = true;
    clearFeedback();

    try {
      const response = await paymentLinkApi.createLink(payload);
      latestIssuedLink.value = response.data.data;
      return response.data.data;
    } catch (error: unknown) {
      handleError(error, 'Gagal membuat link pembayaran.');
      return null;
    } finally {
      isSaving.value = false;
    }
  };

  const cancelLink = async (id: number, reason?: string | null): Promise<PaymentLink | null> => {
    isSaving.value = true;
    clearFeedback();

    try {
      const response = await paymentLinkApi.cancelLink(id, reason);
      if (selectedLink.value?.id === id) {
        selectedLink.value = response.data.data;
      }
      return response.data.data;
    } catch (error: unknown) {
      handleError(error, 'Gagal membatalkan link pembayaran.');
      return null;
    } finally {
      isSaving.value = false;
    }
  };

  const reissueLink = async (
    id: number,
    payload: { allowed_channels?: RemotePaymentMethod[]; ttl_minutes?: number } = {},
  ): Promise<PaymentLink | null> => {
    isSaving.value = true;
    clearFeedback();

    try {
      const response = await paymentLinkApi.reissueLink(id, payload);
      latestIssuedLink.value = response.data.data;
      selectedLink.value = response.data.data;
      return response.data.data;
    } catch (error: unknown) {
      handleError(error, 'Gagal menerbitkan ulang link pembayaran.');
      return null;
    } finally {
      isSaving.value = false;
    }
  };

  const retryStock = async (orderId: number): Promise<boolean> => {
    isSaving.value = true;
    clearFeedback();

    try {
      await paymentLinkApi.retryStock(orderId);
      if (selectedLink.value) {
        await loadLink(selectedLink.value.id);
      }
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal memposting pengurangan stok.');
      return false;
    } finally {
      isSaving.value = false;
    }
  };

  const releaseKds = async (orderId: number): Promise<boolean> => {
    isSaving.value = true;
    clearFeedback();

    try {
      await paymentLinkApi.releaseKds(orderId);
      if (selectedLink.value) {
        await loadLink(selectedLink.value.id);
      }
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal melepas tiket ke KDS.');
      return false;
    } finally {
      isSaving.value = false;
    }
  };

  const loadFormOptions = async (): Promise<void> => {
    try {
      const [productsResponse, channelsResponse] = await Promise.all([
        paymentLinkApi.getFormProducts(),
        paymentLinkApi.getFormSalesChannels(),
      ]);

      const rows = (productsResponse.data.data ?? []) as Array<{
        id: number;
        name: string;
        variants?: Array<{ id: number; name: string; sku: string }>;
      }>;

      formVariants.value = rows.flatMap((product) =>
        (product.variants ?? []).map((variant) => ({
          id: variant.id,
          product_id: product.id,
          product_name: product.name,
          name: variant.name,
          sku: variant.sku,
        })),
      );

      formSalesChannels.value = ((channelsResponse.data.data ?? []) as SalesChannelOption[])
        .filter((channel) => channel.is_active);
    } catch (error: unknown) {
      handleError(error, 'Gagal memuat pilihan produk dan sales channel.');
    }
  };

  const clearLatestIssued = (): void => {
    latestIssuedLink.value = null;
  };

  const clearSelected = (): void => {
    selectedLink.value = null;
  };

  return {
    links,
    pagination,
    channels,
    selectedLink,
    latestIssuedLink,
    formVariants,
    formSalesChannels,
    isLoading,
    isDetailLoading,
    isSaving,
    errorMessage,
    errorCode,
    validationErrors,
    enabledChannels,
    clearFeedback,
    loadChannels,
    loadLinks,
    loadLink,
    createLink,
    cancelLink,
    reissueLink,
    retryStock,
    releaseKds,
    loadFormOptions,
    clearLatestIssued,
    clearSelected,
  };
});
