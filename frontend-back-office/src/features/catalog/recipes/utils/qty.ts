/**
 * Quantity helpers for the recipe builder.
 *
 * The API speaks plain dot-decimal strings ("1.5000") validated by
 * `^\d{1,14}(\.\d{1,4})?$`. The UI displays them the id-ID way ("1,5") and
 * accepts a comma while typing, but always sends the dot form back.
 */

/** Same shape the backend validates: 1-14 whole digits, at most 4 decimals. */
const QTY_PATTERN = /^\d{1,14}(\.\d{1,4})?$/;

/**
 * Normalise a user-entered quantity into the dot-decimal string the API
 * expects ("1,5" -> "1.5", "007.5000" -> "7.5").
 *
 * Returns null when the value is empty, malformed, has more than 4 decimals
 * or is not greater than zero, so it is never silently clamped.
 */
export function normalizeQtyInput(raw: string): string | null {
  const value = raw.trim().replace(/\s/g, '').replace(',', '.');
  if (value === '' || !QTY_PATTERN.test(value)) return null;

  const numeric = Number(value);
  if (!Number.isFinite(numeric) || numeric <= 0) return null;

  const [whole = '', fraction = ''] = value.split('.');
  const trimmedWhole = whole.replace(/^0+(?=\d)/, '');
  const trimmedFraction = fraction.replace(/0+$/, '');

  return trimmedFraction ? `${trimmedWhole}.${trimmedFraction}` : trimmedWhole;
}

/**
 * Render a stored quantity inside a text input: comma decimal and no
 * trailing zeroes ("1.5000" -> "1,5").
 */
export function formatQtyInput(value: string | null | undefined): string {
  const raw = value?.trim() ?? '';
  if (!QTY_PATTERN.test(raw)) return raw;

  const [whole = '', fraction = ''] = raw.split('.');
  const trimmedFraction = fraction.replace(/0+$/, '');
  return trimmedFraction ? `${whole},${trimmedFraction}` : whole;
}

/**
 * Render a quantity for display ("1176.4706" -> "1.176,4706"), or an en dash
 * when the value cannot be evaluated.
 */
export function formatQtyDisplay(value: string | null | undefined): string {
  if (value === null || value === undefined || value.trim() === '') return '–';

  const numeric = Number(value);
  if (!Number.isFinite(numeric)) return '–';

  return new Intl.NumberFormat('id-ID', {
    maximumFractionDigits: 4,
  }).format(numeric);
}
