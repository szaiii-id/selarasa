import { defineStore } from 'pinia';
import { ref } from 'vue';
import { purchasingApi } from '../api/purchasingApi';
import { usePurchasingFeedback } from './purchasingFeedback';
import type {
  GoodsReceipt,
  GoodsReceiptPayload,
  PaginationMeta,
  PurchaseOrder,
  PurchasingListFilters,
} from '../types/purchasing';

const emptyMeta = (): PaginationMeta => ({
  current_page: 1,
  last_page: 1,
  per_page: 15,
  total: 0,
});

export const useGoodsReceiptStore = defineStore('goodsReceipt', () => {
  const receipts = ref<GoodsReceipt[]>([]);
  const receivablePos = ref<PurchaseOrder[]>([]);
  const current = ref<GoodsReceipt | null>(null);
  const meta = ref<PaginationMeta>(emptyMeta());
  const isLoading = ref(false);
  const isSaving = ref(false);
  const feedback = usePurchasingFeedback();

  const fetchList = async (params: PurchasingListFilters = {}): Promise<boolean> => {
    isLoading.value = true;
    feedback.clearErrors();
    try {
      const response = await purchasingApi.listGoodsReceipts(params);
      receipts.value = response.data.data;
      meta.value = response.data.meta ?? emptyMeta();
      return true;
    } catch (error: unknown) {
      feedback.handleError(error, 'Gagal memuat penerimaan barang.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const fetchReceivablePos = async (): Promise<boolean> => {
    try {
      const response = await purchasingApi.listReceivablePos();
      receivablePos.value = response.data.data;
      return true;
    } catch (error: unknown) {
      feedback.handleError(error, 'Gagal memuat purchase order yang dapat diterima.');
      return false;
    }
  };

  const fetchDetail = async (id: number): Promise<boolean> => {
    isLoading.value = true;
    feedback.clearErrors();
    try {
      const response = await purchasingApi.showGoodsReceipt(id);
      current.value = response.data.data;
      return true;
    } catch (error: unknown) {
      current.value = null;
      feedback.handleError(error, 'Gagal memuat detail penerimaan barang.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const runMutation = async (
    request: () => Promise<{ data: { data: GoodsReceipt } }>,
    fallback: string,
  ): Promise<GoodsReceipt | null> => {
    isSaving.value = true;
    feedback.clearErrors();
    try {
      const response = await request();
      current.value = response.data.data;
      return response.data.data;
    } catch (error: unknown) {
      feedback.handleError(error, fallback);
      return null;
    } finally {
      isSaving.value = false;
    }
  };

  const create = (payload: GoodsReceiptPayload): Promise<GoodsReceipt | null> =>
    runMutation(
      () => purchasingApi.createGoodsReceipt(payload),
      'Gagal membuat draft penerimaan barang.',
    );

  const update = (id: number, payload: GoodsReceiptPayload): Promise<GoodsReceipt | null> =>
    runMutation(
      () => purchasingApi.updateGoodsReceipt(id, payload),
      'Gagal memperbarui draft penerimaan barang.',
    );

  const post = (id: number, version: number, idempotencyKey: string): Promise<GoodsReceipt | null> =>
    runMutation(
      () => purchasingApi.postGoodsReceipt(id, version, idempotencyKey),
      'Gagal memposting penerimaan barang.',
    );

  const cancel = (id: number, version: number, reason: string): Promise<GoodsReceipt | null> =>
    runMutation(
      () => purchasingApi.cancelGoodsReceipt(id, version, reason),
      'Gagal membatalkan penerimaan barang.',
    );

  return {
    receipts,
    receivablePos,
    current,
    meta,
    isLoading,
    isSaving,
    ...feedback,
    fetchList,
    fetchReceivablePos,
    fetchDetail,
    create,
    update,
    post,
    cancel,
  };
});
