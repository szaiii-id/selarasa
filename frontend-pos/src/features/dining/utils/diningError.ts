import type { OrderError, OrderErrorCode } from '@shared/types/order';

/**
 * Indonesian copy for dining / open-bill failures the cashier can fix or
 * retry. The backend message stays the source of truth for unknown codes.
 */
const DINING_ERROR_MESSAGES: Partial<Record<OrderErrorCode, string>> = {
  open_bill_not_open: 'Tagihan sudah tidak terbuka.',
  table_occupied: 'Meja sudah memiliki tagihan terbuka.',
  has_draft_items: 'Kirim atau hapus draf item terlebih dahulu.',
  empty_bill: 'Tagihan belum memiliki item aktif.',
  item_not_fired: 'Hanya item yang sudah dikirim ke dapur yang dapat dipisah.',
  split_leaves_no_fired_item: 'Tagihan sumber harus menyisakan minimal satu item fired.',
  cannot_move_split_bill:
    'Grup tagihan dengan lebih dari satu tagihan terbuka tidak dapat dipindahkan meja.',
  cannot_modify_equal_split_share:
    'Bagian bagi rata tidak dapat ditambah, di-void, digabung, atau dipisah lagi.',
  equal_split_partially_settled:
    'Sebagian bagian bagi rata sudah dibayar; sisa grup tidak dapat dibatalkan.',
  payment_intent_pending: 'Masih ada QRIS yang menunggu pembayaran. Selesaikan atau batalkan dulu.',
  payment_unsettled_exists:
    'Pembayaran QRIS perlu ditindaklanjuti Back Office sebelum tagihan diubah.',
  supervisor_approval_required:
    'Persetujuan supervisor diperlukan untuk memisah atau mencetak ulang bill ini.',
  invalid_supervisor_credentials: 'Username atau PIN supervisor tidak valid.',
  idempotency_conflict: 'Permintaan ini sudah diproses dengan data yang berbeda.',
  version_conflict: 'Tagihan sudah berubah. Muat ulang lalu coba lagi.',
  insufficient_available_stock: 'Stok bahan tidak mencukupi.',
  shift_overtime_locked: 'Shift sudah melewati batas waktu; operasi tagihan dikunci.',
  validation: 'Data tidak valid. Periksa kembali pilihan item dan alasan.',
};

export const withDiningErrorMessage = (error: OrderError): OrderError => {
  const message = DINING_ERROR_MESSAGES[error.code];

  return message === undefined ? error : { ...error, message };
};
