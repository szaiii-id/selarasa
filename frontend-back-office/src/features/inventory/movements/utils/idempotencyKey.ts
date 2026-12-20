/**
 * Idempotency key untuk aksi tulis yang tidak boleh terjadi dua kali
 * (reversal). `crypto.randomUUID` tersedia di browser modern dan jsdom;
 * fallback menjaga kompatibilitas lingkungan lama.
 */
export const createIdempotencyKey = (): string => {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID();
  }

  return `rev-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`;
};
