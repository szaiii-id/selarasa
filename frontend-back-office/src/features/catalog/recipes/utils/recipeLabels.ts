import type { StockMode } from '@/features/catalog/products/types/product';
import type {
  CostStatus,
  MarginStatus,
  RecipeRevisionChangeType,
} from '../types/recipe';

/**
 * Shared labels and tones for the recipe overview.
 *
 * Every status is rendered as text inside its badge; the colour only
 * reinforces it, never carries the meaning alone.
 */

export const STOCK_MODE_LABELS: Record<StockMode, string> = {
  recipe: 'Resep',
  direct: 'Langsung',
  none: 'Tanpa stok',
};

export const COST_STATUS_LABELS: Record<CostStatus, string> = {
  not_applicable: 'Tidak berlaku',
  missing_recipe: 'Belum ada resep',
  incomplete: 'HPP belum lengkap',
  complete: 'HPP lengkap',
};

export const MARGIN_STATUS_LABELS: Record<MarginStatus, string> = {
  not_applicable: 'Tidak berlaku',
  incomplete: 'HPP belum lengkap',
  pricing_missing: 'Harga belum diatur',
  unpriced: 'Harga nol',
  negative: 'Margin negatif',
  warning: 'Melebihi target',
  healthy: 'Sehat',
};

export type BadgeTone = 'success' | 'warning' | 'error' | 'info' | 'neutral';

/** Audit log entries: the label is always shown next to the version. */
export const REVISION_CHANGE_LABELS: Record<RecipeRevisionChangeType, string> = {
  create: 'Dibuat',
  update: 'Diperbarui',
  copy: 'Disalin',
  clear: 'Dikosongkan',
};

export const REVISION_CHANGE_TONES: Record<RecipeRevisionChangeType, BadgeTone> = {
  create: 'success',
  update: 'info',
  copy: 'warning',
  clear: 'error',
};

export const COST_STATUS_TONES: Record<CostStatus, BadgeTone> = {
  not_applicable: 'neutral',
  missing_recipe: 'neutral',
  incomplete: 'warning',
  complete: 'success',
};

export const MARGIN_STATUS_TONES: Record<MarginStatus, BadgeTone> = {
  not_applicable: 'neutral',
  incomplete: 'neutral',
  pricing_missing: 'info',
  unpriced: 'warning',
  negative: 'error',
  warning: 'warning',
  healthy: 'success',
};

/** Static class maps: Tailwind only emits classes it can see literally. */
export const BADGE_TONE_CLASSES: Record<BadgeTone, string> = {
  success: 'bg-success/10 text-success border-success/20',
  warning: 'bg-warning/10 text-warning border-warning/20',
  error: 'bg-error/10 text-error border-error/20',
  info: 'bg-info/10 text-info border-info/20',
  neutral: 'bg-text-secondary/10 text-text-secondary border-text-secondary/20',
};

export const BADGE_DOT_CLASSES: Record<BadgeTone, string> = {
  success: 'bg-success',
  warning: 'bg-warning',
  error: 'bg-error',
  info: 'bg-info',
  neutral: 'bg-text-secondary',
};
