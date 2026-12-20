/**
 * Money helpers for the catalog.
 *
 * The API accepts and returns NUMERIC(18,2) amounts as plain decimal strings
 * ("28000.00"). Values are kept as strings end to end; Number() is only ever
 * used for display, never for the payload.
 */

/** Same shape the backend validates: up to 16 digits and 2 decimals. */
const DECIMAL_PATTERN = /^\d{1,16}(\.\d{1,2})?$/;

/** "Rp 28.000" / "Rp28.000" prefix typed by the user. */
const RUPIAH_PREFIX = /^rp\.?\s*/i;

/**
 * Normalise a user-entered Rupiah amount into the plain decimal string the
 * API expects ("28000.00").
 *
 * Accepts Indonesian habits: thousands dots ("28.000"), comma decimals
 * ("28000,5") and a "Rp" prefix. Returns null when the amount cannot be
 * represented with at most two decimals (never silently truncates).
 */
export function normalizeMoneyInput(raw: string): string | null {
  let value = raw.trim().replace(RUPIAH_PREFIX, '').replace(/\s/g, '');

  if (value === '') return null;

  if (/^\d{1,3}(\.\d{3})+$/.test(value)) {
    // Pure id-ID grouping: 28.000 / 1.234.567
    value = value.replace(/\./g, '');
  } else if (/^\d{1,3}(\.\d{3})+,\d{1,2}$/.test(value)) {
    // Grouping plus a comma decimal: 28.000,50
    value = value.replace(/\./g, '').replace(',', '.');
  } else if (/^\d+,\d{1,2}$/.test(value)) {
    // Comma decimal without grouping: 28000,5
    value = value.replace(',', '.');
  }

  if (!DECIMAL_PATTERN.test(value)) return null;

  const [whole, fraction = ''] = value.split('.');
  return `${whole}.${fraction.padEnd(2, '0')}`;
}
