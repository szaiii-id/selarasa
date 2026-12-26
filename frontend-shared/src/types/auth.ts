/**
 * Available user roles in the system.
 */
export type UserRole = 'admin' | 'manager' | 'inventory' | 'cashier' | 'kitchen';

/**
 * Credentials submitted to the login endpoint.
 */
export interface LoginCredentials {
  username?: string;
  password?: string;
  _isRetry?: boolean;
}

/**
 * Represents the authenticated user structure from the database.
 */
export interface User {
  id: string;
  name: string;
  username: string;
  role: UserRole;
  is_active: boolean;
  joined_at: string | null;
}

export interface OutletSummary {
  id: number;
  code: string;
  name: string;
  timezone: string;
  is_active: boolean;
  is_primary: boolean;
}

export interface AuthDataPayload {
  user: User;
  accessible_outlets?: OutletSummary[];
  default_outlet_id?: number | null;
}

/**
 * Represents the standard API response wrapper from the backend.
 */
export interface AuthResponse {
  message: string;
  data: AuthDataPayload;
}