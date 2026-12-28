import { formatCurrency } from './format';

export interface SelfOrderApiErrorLike {
  status?: number;
  code?: string | null;
  message?: string | null;
  pricing?: {
    subtotal?: string;
    service_charge_amount?: string;
    tax_amount?: string;
    estimated_total?: string;
  };
  errors?: Record<string, string[]>;
}

export function extractSelfOrderError(error: unknown): SelfOrderApiErrorLike {
  if (typeof error === 'object' && error !== null && 'response' in error) {
    const response = (
      error as {
        response?: {
          status?: number;
          data?: {
            code?: string;
            message?: string;
            pricing?: SelfOrderApiErrorLike['pricing'];
            errors?: Record<string, string[]>;
          };
        };
      }
    ).response;
    const data = response?.data;

    return {
      status: response?.status,
      code: data?.code ?? null,
      message: data?.message ?? null,
      pricing: data?.pricing,
      errors: data?.errors,
    };
  }

  if (error instanceof Error && error.message) {
    return { message: error.message };
  }

  return { message: null };
}

const PUBLIC_MESSAGES: Record<string, string> = {
  self_order_disabled: 'Self order sedang tidak tersedia.',
  table_qr_not_found: 'QR meja tidak valid atau sudah tidak berlaku.',
  self_order_channel_invalid: 'Self order belum dikonfigurasi dengan benar.',
  outlet_not_accepting_orders: 'Restoran sedang belum menerima pesanan.',
  open_bill_locked_by_split: 'Pesanan belum dapat dikirim, silakan panggil staf.',
  open_bill_channel_mismatch: 'Pesanan belum dapat dikirim, silakan panggil staf.',
  open_bill_has_pending_payment: 'Tagihan meja sedang diproses. Silakan panggil staf.',
  table_pending_limit_reached: 'Masih ada pesanan yang menunggu konfirmasi kasir. Tunggu sebentar.',
  price_changed: 'Harga menu telah berubah. Silakan periksa kembali pesanan.',
  item_unavailable: 'Ada item yang sedang tidak tersedia. Silakan perbarui pesanan.',
  items_required: 'Pilih minimal satu item terlebih dahulu.',
  items_limit_exceeded: 'Jumlah item melebihi batas pesanan.',
  idempotency_key_payload_mismatch: 'Pesanan berubah. Silakan kirim ulang.',
  idempotency_key_invalid: 'Permintaan tidak valid. Muat ulang halaman lalu coba lagi.',
  self_order_invalid_state: 'Pesanan sudah tidak dapat diubah.',
  self_order_request_expired: 'Pesanan sudah kedaluwarsa.',
  self_order_request_not_found: 'Pesanan tidak ditemukan.',
};

export function publicSelfOrderErrorMessage(info: SelfOrderApiErrorLike, fallback: string): string {
  if (info.code && PUBLIC_MESSAGES[info.code]) {
    return PUBLIC_MESSAGES[info.code]!;
  }
  if (!info.status && info.message) {
    return 'Koneksi terputus. Periksa internet lalu coba lagi.';
  }
  return info.message ?? fallback;
}

const STAFF_MESSAGES: Record<string, string> = {
  price_changed_since_submit: 'Harga menu berubah sejak tamu mengirim pesanan. Minta tamu memuat ulang menu.',
  item_unavailable: 'Ada item yang habis atau tidak tersedia. Pesanan tetap menunggu.',
  open_bill_locked_by_split: 'Tagihan meja sedang dipisah. Selesaikan split terlebih dahulu.',
  open_bill_channel_mismatch: 'Tagihan meja memakai channel berbeda.',
  open_bill_has_pending_payment: 'Tagihan meja sedang dalam proses pembayaran.',
  self_order_invalid_state: 'Pesanan sudah diproses atau kedaluwarsa.',
  self_order_request_expired: 'Pesanan sudah kedaluwarsa.',
  no_open_shift: 'Shift kasir tidak aktif.',
  table_pending_limit_reached: 'Batas pesanan pending meja tercapai.',
  self_order_channel_invalid: 'Channel Self Order tidak aktif di outlet.',
  self_order_disabled: 'Self Order sedang nonaktif.',
};

export function staffSelfOrderErrorMessage(info: SelfOrderApiErrorLike, fallback: string): string {
  if (info.code && STAFF_MESSAGES[info.code]) {
    return STAFF_MESSAGES[info.code]!;
  }
  if (!info.status && info.message) {
    return 'Koneksi terputus. Periksa jaringan lalu coba lagi.';
  }
  return info.message ?? fallback;
}

export function formatSelfOrderPriceChanged(info: SelfOrderApiErrorLike): string {
  const total = info.pricing?.estimated_total;
  return total
    ? `Harga menu berubah. Total terbaru ${formatCurrency(total)}.`
    : 'Harga menu berubah. Silakan periksa kembali pesanan.';
}
