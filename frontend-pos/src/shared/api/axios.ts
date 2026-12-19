import { createApiClient } from '@shared/http/createApiClient';

/**
 * Global Axios instance configured for the Laravel RESTful backend.
 * Includes credentials and XSRF token support required for Sanctum SPA authentication.
 */
const api = createApiClient({
  baseURL: import.meta.env.VITE_API_BASE_URL,
  onError: (error, status) => {
    if (status !== undefined && status >= 500) {
      (error as { userMessage?: string }).userMessage =
        'Server is currently unavailable. Please try again later.';
    }
  },
});

export default api;
