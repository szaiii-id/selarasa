/**
 * ==========================================
 * MENU PRODUCT CATEGORY
 * ==========================================
 */

/**
 * Product category resource returned by
 * GET /backoffice/catalog/product-categories.
 * The API caps the tree at two levels: a category either has no parent
 * (level 0) or is a subcategory of a level-0 category.
 */
export interface ProductCategory {
  id: number;
  parent_id: number | null;
  name: string;
  slug: string;
  sort_order: number;
  is_active: boolean;
  created_at: string | null;
  updated_at: string | null;
}

/**
 * Payload for creating or updating a menu category.
 */
export interface ProductCategoryPayload {
  name: string;
  parent_id: number | null;
  sort_order: number;
  is_active: boolean;
}

/**
 * Query parameters accepted by the category index endpoint.
 */
export interface ProductCategoryFilters {
  search?: string;
  parent_id?: number;
  is_active?: boolean;
  all?: 'true' | 'false';
  page?: number;
  per_page?: number;
}

/**
 * Filter values kept in the page and synced to the URL.
 * Everything but `page` stays a string so URL hydration is lossless.
 */
export interface ProductCategoryFilterState {
  search: string;
  parent_id: string;
  is_active: string;
  page: number;
}

/**
 * Pagination metadata sent by Laravel for paginated listings.
 */
export interface ProductCategoryPagination {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}
