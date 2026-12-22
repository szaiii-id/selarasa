/**
 * Idempotency key untuk aksi tulis yang tidak boleh terjadi dua kali
 * (reversal, bulk pricing). `crypto.randomUUID` tersedia di browser modern
 * dan jsdom; fallback tetap menghasilkan bentuk UUID v4 karena backend
 * memvalidasi header sebagai UUID.
 */
export const createIdempotencyKey = (): string => {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID();
  }

  const hex = (length: number): string =>
    Array.from({ length }, () => Math.floor(Math.random() * 16).toString(16)).join('');

  // RFC 4122 v4 shape: xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx with y in 8..b.
  return `${hex(8)}-${hex(4)}-4${hex(3)}-${['8', '9', 'a', 'b'][Math.floor(Math.random() * 4)]}${hex(3)}-${hex(12)}`;
};
