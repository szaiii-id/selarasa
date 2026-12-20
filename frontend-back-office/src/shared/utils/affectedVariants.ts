import { isApiError } from '@shared/utils/getErrorMessage';

/**
 * One variant that still uses the recipe a master-data write would break.
 * Mirrors the `errors.affected_variants` payload of a 409 from the backend
 * (App\Exceptions\RecipeInUseException).
 */
export interface AffectedVariant {
  product_id: number;
  product_name: string;
  variant_id: number;
  variant_sku: string;
  variant_name: string;
}

const asText = (value: unknown, fallback: string): string =>
  typeof value === 'string' && value.trim() !== '' ? value : fallback;

const toAffectedVariant = (value: unknown): AffectedVariant | null => {
  if (typeof value !== 'object' || value === null) return null;

  const row = value as Record<string, unknown>;
  const productId = Number(row.product_id);
  const variantId = Number(row.variant_id);

  if (!Number.isInteger(productId) || !Number.isInteger(variantId)) return null;

  return {
    product_id: productId,
    product_name: asText(row.product_name, `Produk #${productId}`),
    variant_id: variantId,
    variant_sku: asText(row.variant_sku, '–'),
    variant_name: asText(row.variant_name, `Varian #${variantId}`),
  };
};

/**
 * Read the affected variants out of a 409 error, tolerating any other error:
 * a missing or malformed payload simply yields an empty list, so callers can
 * render the alert with `v-if="affectedVariants.length"` without extra checks.
 */
export function extractAffectedVariants(error: unknown): AffectedVariant[] {
  if (!isApiError(error)) return [];

  const errors = (
    error.response?.data as { errors?: Record<string, unknown> } | undefined
  )?.errors;
  const raw = errors?.affected_variants;

  if (!Array.isArray(raw)) return [];

  return raw
    .map(toAffectedVariant)
    .filter((variant): variant is AffectedVariant => variant !== null);
}
