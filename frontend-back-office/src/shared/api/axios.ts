import { createApiClient } from '@shared/http/createApiClient';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';

/**
 * Global Axios instance configured for the Laravel RESTful backend.
 * Includes credentials and XSRF token support required for Sanctum SPA authentication.
 *
 * Response handling:
 * - 401: redirects unauthenticated users to the login page (shared).
 * - 403/422: passed down to components/stores for role and validation handling.
 * - 429: rejected with a rate-limiting message.
 * - 500+: rejected with a server error message.
 */

const api = createApiClient({
  baseURL: import.meta.env.VITE_API_BASE_URL,
  onError: (_error, status) => {
    if (status === 429) {
      return new Error('Too many requests. Please try again later.');
    }
    if (status !== undefined && status >= 500) {
      return new Error('Server is currently unavailable. Please try again later.');
    }
  },
});

api.interceptors.request.use((config) => {
  try {
    const store = useActiveOutletStore();
    if (store.activeOutletId !== null) {
      config.headers = config.headers ?? {};
      (config.headers as Record<string, string>)['X-Outlet-Id'] = String(store.activeOutletId);
    }
  } catch {
    // store not ready; skip
  }

  return config;
});

export default api;
