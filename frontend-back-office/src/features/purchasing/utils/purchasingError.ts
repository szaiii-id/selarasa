import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';

const CODE_MESSAGES: Record<string, string> = {
  invalid_status: 'Status dokumen tidak mengizinkan aksi ini.',
  version_conflict: 'Data sudah berubah. Muat ulang halaman lalu coba lagi.',
  gr_exceeds_po_remaining: 'Jumlah yang diterima melebihi sisa kuantitas purchase order.',
  inventory_target_needs_cost_baseline:
    'Stok bahan masih belum memiliki baseline biaya. Selesaikan baseline biaya bahan terlebih dahulu.',
  invoice_exceeds_goods_receipt: 'Jumlah yang ditagihkan melebihi barang yang sudah diterima.',
  duplicate_invoice_number: 'Nomor invoice supplier sudah tercatat untuk supplier ini.',
  invoice_overpayment: 'Pembayaran melebihi sisa tagihan invoice.',
  invoice_not_voidable: 'Invoice yang sudah memiliki pembayaran tidak dapat dibatalkan.',
  po_has_draft_receipts: 'Purchase order masih memiliki draft penerimaan barang.',
  po_has_goods_receipts: 'Purchase order sudah memiliki penerimaan barang.',
  items_not_editable: 'Item purchase order tidak dapat diubah.',
  outlet_inactive: 'Outlet aktif sedang nonaktif. Dokumen hanya dapat dibaca.',
  outlet_context_mismatch: 'Dokumen ini milik outlet lain.',
  idempotency_conflict: 'Kunci idempotensi sudah dipakai dengan data yang berbeda.',
};

export interface PurchasingErrorInfo {
  message: string;
  code: string | null;
  errors: Record<string, string[]>;
}

export const parsePurchasingError = (error: unknown, fallback: string): PurchasingErrorInfo => {
  if (!isApiError(error)) {
    return { message: getErrorMessage(error, fallback), code: null, errors: {} };
  }

  const data = (error.response?.data ?? {}) as {
    code?: unknown;
    message?: unknown;
    errors?: unknown;
  };
  const code = typeof data.code === 'string' ? data.code : null;
  const message =
    (code !== null ? CODE_MESSAGES[code] : undefined) ??
    (typeof data.message === 'string' && data.message.trim() !== '' ? data.message : null) ??
    (code !== null ? CODE_MESSAGES[code] : undefined) ??
    getErrorMessage(error, fallback);

  const errors: Record<string, string[]> = {};
  if (typeof data.errors === 'object' && data.errors !== null && !Array.isArray(data.errors)) {
    for (const [key, value] of Object.entries(data.errors as Record<string, unknown>)) {
      if (Array.isArray(value)) {
        errors[key] = value.map((item) => String(item));
      }
    }
  }

  return { message, code, errors };
};
