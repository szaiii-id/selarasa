/**
 * ==========================================
 * FORMAT & PARSE ANGKA INVENTORY
 * ==========================================
 * Tampilan memakai format Indonesia ("1.234,56"), payload API selalu
 * decimal string dengan titik ("1234.56"). Backend memakai bcmath, jadi
 * jangan pernah mengirim float mentah dari input pengguna.
 */

export type NumberInputKind = 'quantity' | 'money';

const GROUP_SEPARATOR = '.';
const DECIMAL_SEPARATOR = ',';

/**
 * Ambil hanya karakter angka, titik, koma, dan minus di awal.
 */
const sanitize = (raw: string): string => raw.trim().replace(/\s+/g, '');

/**
 * Parse angka yang diketik pengguna (format Indonesia atau internasional).
 *
 * Aturan pemisah:
 * - Ada koma dan titik  -> pemisah terakhir adalah desimal, sisanya grouping.
 * - Hanya koma          -> koma desimal (kebiasaan Indonesia).
 * - Hanya titik         -> `quantity`: titik desimal ("1.5 kg"),
 *                          `money`: titik grouping ("12.500" = 12.500 rupiah).
 * - Tanpa pemisah       -> angka biasa.
 *
 * @returns null bila input kosong / bukan angka.
 */
export function parseLocaleNumber(
  raw: string | number | null | undefined,
  kind: NumberInputKind = 'quantity',
): number | null {
  if (raw === null || raw === undefined) return null;
  if (typeof raw === 'number') return Number.isFinite(raw) ? raw : null;

  let value = sanitize(raw);
  if (value === '' || value === '-' || value === '.' || value === ',') return null;

  let negative = false;
  if (value.startsWith('-')) {
    negative = true;
    value = value.slice(1);
  }

  const hasComma = value.includes(DECIMAL_SEPARATOR);
  const hasDot = value.includes(GROUP_SEPARATOR);

  if (hasComma && hasDot) {
    // Pemisah terakhir menentukan desimal.
    const decimalIsComma =
      value.lastIndexOf(DECIMAL_SEPARATOR) > value.lastIndexOf(GROUP_SEPARATOR);
    if (decimalIsComma) {
      value = value.replace(/\./g, '').replace(',', '.');
    } else {
      value = value.replace(/,/g, '');
    }
  } else if (hasComma) {
    value = value.replace(',', '.');
  } else if (hasDot && kind === 'money') {
    // Titik pada input uang: grouping ("12.500") hanya bila tiap grup
    // setelah titik pertama tepat 3 digit; selain itu desimal ("12.5").
    const groups = value.split('.');
    const looksGrouped = groups.length > 1 && groups.slice(1).every((group) => group.length === 3);
    value = looksGrouped ? value.replace(/\./g, '') : value;
  }

  // Setelah normalisasi hanya boleh tersisa satu titik desimal.
  if (!/^\d+(\.\d+)?$/.test(value)) return null;

  const parsed = Number(value);
  if (!Number.isFinite(parsed)) return null;

  return negative ? -parsed : parsed;
}

/**
 * Decimal string untuk payload API (selalu titik, tanpa grouping).
 */
export function toApiDecimal(
  value: number | string | null | undefined,
  scale = 4,
  kind: NumberInputKind = 'quantity',
): string {
  const parsed = parseLocaleNumber(value, kind);
  if (parsed === null) return (0).toFixed(scale);

  const rounded = Number(parsed.toFixed(scale));
  return (Object.is(rounded, -0) ? 0 : rounded).toFixed(scale);
}

/**
 * Parse decimal string dari API (selalu titik desimal, tanpa grouping).
 * Berbeda dari `parseLocaleNumber` yang menebak format ketikan pengguna.
 */
export function parseApiDecimal(value: string | number | null | undefined): number | null {
  if (value === null || value === undefined || value === '') return null;
  const parsed = typeof value === 'number' ? value : Number(value);
  return Number.isFinite(parsed) ? parsed : null;
}

/**
 * Format angka dari API dengan grouping Indonesia.
 */
export function formatApiNumber(
  value: string | number | null | undefined,
  maximumFractionDigits = 4,
): string {
  const parsed = parseApiDecimal(value);
  if (parsed === null) return '—';

  return new Intl.NumberFormat('id-ID', { maximumFractionDigits }).format(parsed);
}

/**
 * Rupiah dari decimal string API.
 */
export function formatApiCurrency(
  value: string | number | null | undefined,
  maximumFractionDigits = 0,
): string {
  const parsed = parseApiDecimal(value);
  if (parsed === null) return '—';

  return `Rp ${new Intl.NumberFormat('id-ID', { maximumFractionDigits }).format(parsed)}`;
}

/**
 * Persen dari decimal string API (mis. variance_percent "12.3400").
 */
export function formatApiPercent(
  value: string | number | null | undefined,
  maximumFractionDigits = 2,
): string {
  const parsed = parseApiDecimal(value);
  if (parsed === null) return '—';

  return `${new Intl.NumberFormat('id-ID', { maximumFractionDigits }).format(parsed)}%`;
}

/**
 * Persen bertanda dari decimal string API.
 */
export function formatSignedApiPercent(
  value: string | number | null | undefined,
  maximumFractionDigits = 2,
): string {
  const parsed = parseApiDecimal(value);
  if (parsed === null) return '—';

  const formatted = formatApiPercent(Math.abs(parsed), maximumFractionDigits);
  return `${parsed >= 0 ? '+' : '-'}${formatted}`;
}

/**
 * Perubahan persen antara dua decimal string API.
 */
export function apiPercentChange(
  from: string | number | null | undefined,
  to: string | number | null | undefined,
): number | null {
  const base = parseApiDecimal(from);
  const next = parseApiDecimal(to);
  if (base === null || next === null || base === 0) return null;

  return ((next - base) / Math.abs(base)) * 100;
}

/**
 * Format angka gaya Indonesia, maksimal `maximumFractionDigits` desimal.
 */
export function formatNumberID(
  value: number | string | null | undefined,
  maximumFractionDigits = 4,
  kind: NumberInputKind = 'quantity',
): string {
  const parsed = parseLocaleNumber(value, kind);
  if (parsed === null) return '—';

  return new Intl.NumberFormat('id-ID', {
    maximumFractionDigits,
  }).format(parsed);
}

/**
 * Rupiah tanpa desimal untuk ringkasan harga.
 */
export function formatCurrencyID(
  value: number | string | null | undefined,
  maximumFractionDigits = 0,
): string {
  const parsed = parseLocaleNumber(value, 'money');
  if (parsed === null) return '—';

  return `Rp ${new Intl.NumberFormat('id-ID', {
    maximumFractionDigits,
  }).format(parsed)}`;
}

/**
 * Persen gaya Indonesia, mis. "12,34%".
 */
export function formatPercentID(
  value: number | string | null | undefined,
  maximumFractionDigits = 2,
): string {
  const parsed = parseLocaleNumber(value);
  if (parsed === null) return '—';

  return `${new Intl.NumberFormat('id-ID', {
    maximumFractionDigits,
  }).format(parsed)}%`;
}

/**
 * Persen bertanda, mis. "+12,34%" / "-4,10%".
 */
export function formatSignedPercentID(
  value: number | string | null | undefined,
  maximumFractionDigits = 2,
): string {
  const parsed = parseLocaleNumber(value);
  if (parsed === null) return '—';

  const formatted = formatPercentID(Math.abs(parsed), maximumFractionDigits);
  return `${parsed >= 0 ? '+' : '-'}${formatted}`;
}

/**
 * Hitung perubahan persen dari dua decimal string.
 * @returns null bila nilai awal 0 (tidak ada basis pembanding).
 */
export function percentChange(from: string | number, to: string | number): number | null {
  const base = parseLocaleNumber(from);
  const next = parseLocaleNumber(to);
  if (base === null || next === null || base === 0) return null;

  return ((next - base) / Math.abs(base)) * 100;
}
