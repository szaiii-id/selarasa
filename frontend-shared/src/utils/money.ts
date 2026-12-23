/**
 * Exact money helpers. Amounts travel as 2-decimal strings and are summed as
 * BigInt minor units, never as floats.
 */

const MONEY_PATTERN = /^-?\d+(\.\d{1,2})?$/;

/** Parse a money string ("35000", "35000.5", "35000.50") into minor units. */
export const toMinorUnits = (value: string): bigint => {
  const trimmed = value.trim();

  if (!MONEY_PATTERN.test(trimmed)) {
    throw new Error(`Invalid money value: ${value}`);
  }

  const negative = trimmed.startsWith('-');
  const [integer, fraction = ''] = trimmed.replace('-', '').split('.');
  const minor = BigInt(integer + fraction.padEnd(2, '0'));

  return negative ? -minor : minor;
};

/** Render minor units back as a 2-decimal string. */
export const fromMinorUnits = (value: bigint): string => {
  const negative = value < 0n;
  const absolute = (negative ? -value : value).toString().padStart(3, '0');
  const integer = absolute.slice(0, -2);
  const fraction = absolute.slice(-2);

  return `${negative ? '-' : ''}${integer}.${fraction}`;
};

/**
 * Display format: "Rp 35.000" or "Rp 35.000,50". Built from the string, so no
 * float ever touches the amount.
 */
export const formatRupiah = (value: bigint): string => {
  const negative = value < 0n;
  const absolute = (negative ? -value : value).toString().padStart(3, '0');
  const integer = absolute.slice(0, -2).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
  const fraction = absolute.slice(-2);

  return `${negative ? '-' : ''}Rp ${integer}${fraction === '00' ? '' : `,${fraction}`}`;
};

/**
 * Boundary helper for numeric form inputs (Rupiah, no cents): the UI keeps
 * numbers for input convenience, the API always receives a 2-decimal string.
 * Exact for integer Rupiah below Number.MAX_SAFE_INTEGER.
 */
export const moneyStringFromInput = (value: number): string => {
  if (!Number.isFinite(value) || value < 0) {
    throw new Error(`Invalid money value: ${value}`);
  }

  return value.toFixed(2);
};
