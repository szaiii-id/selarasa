/**
 * Percentage helpers for the food cost target and the overview columns.
 *
 * The API speaks dot-decimal strings ("35.00", "18.75"). The UI displays
 * them the id-ID way ("35,00%") and accepts a comma decimal in the input,
 * but always sends back the dot form the backend validates.
 */

/** Same shape the backend validates: 1-3 digits, at most two decimals. */
const PERCENT_PATTERN = /^\d{1,3}(\.\d{1,2})?$/;

/**
 * Normalise a user-entered percentage into the dot-decimal string the API
 * expects ("35.00").
 *
 * Accepts a comma decimal ("32,5") and an optional "%" suffix. Returns null
 * when the value is empty, not a number or outside the 0.01-100 range the
 * backend enforces, so it is never silently clamped.
 */
export function normalizePercentInput(raw: string): string | null {
  const value = raw.trim().replace(/\s/g, '').replace(/%$/, '');
  if (value === '') return null;

  const normalized = value.replace(',', '.');
  if (!PERCENT_PATTERN.test(normalized)) return null;

  const numeric = Number(normalized);
  if (!Number.isFinite(numeric) || numeric < 0.01 || numeric > 100) return null;

  const [whole = '', fraction = ''] = normalized.split('.');
  const trimmedWhole = whole.replace(/^0+(?=\d)/, '');
  return `${trimmedWhole}.${fraction.padEnd(2, '0')}`;
}

/**
 * Render a stored percentage inside a text input: comma decimal and no
 * trailing zeroes ("35.00" -> "35", "32.50" -> "32,5").
 */
export function formatPercentInput(value: string | null | undefined): string {
  const raw = value?.trim() ?? '';
  if (!PERCENT_PATTERN.test(raw)) return raw;

  const [whole = '', fraction = ''] = raw.split('.');
  const trimmedFraction = fraction.replace(/0+$/, '');
  return trimmedFraction ? `${whole},${trimmedFraction}` : whole;
}

/**
 * Render a percentage for display ("18.75" -> "18,75%"), or an en dash when
 * the value cannot be evaluated.
 */
export function formatPercentDisplay(value: string | null | undefined): string {
  if (value === null || value === undefined || value.trim() === '') return '–';

  const numeric = Number(value);
  if (!Number.isFinite(numeric)) return '–';

  return `${new Intl.NumberFormat('id-ID', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  }).format(numeric)}%`;
}
