import axios, { type AxiosInstance } from 'axios';

export interface ApiClientOptions {
  /** Base URL of the Laravel API, e.g. `http://selarasa:8000/api/v1`. */
  baseURL: string;
  /** Request timeout in milliseconds. Defaults to 8000. */
  timeout?: number;
  /**
   * Transform or annotate an error before it is rejected.
   * Return a value to reject with it, or `undefined` to reject with the original error.
   */
  onError?: (error: unknown, status: number | undefined) => unknown;
}

interface HttpErrorLike {
  response?: { status?: number };
  config?: { url?: string };
}

/**
 * Creates the shared Axios instance used by both SPAs.
 *
 * Common behavior: JSON headers, credentials + XSRF support for Sanctum,
 * and a 401 redirect to /login (except for the initial /auth/me check).
 * App-specific error handling is injected through `onError`.
 */
export function createApiClient({
  baseURL,
  timeout = 8000,
  onError,
}: ApiClientOptions): AxiosInstance {
  const api = axios.create({
    baseURL,
    timeout,
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
    },
    withCredentials: true,
    withXSRFToken: true,
  });

  api.interceptors.response.use(
    (response) => response,
    (error: unknown) => {
      const httpError = error as HttpErrorLike;
      const status = httpError.response?.status;
      const requestUrl = httpError.config?.url || '';

      if (status === 401) {
        const isAuthCheck = requestUrl.includes('/auth/me');
        if (!isAuthCheck && typeof window !== 'undefined' && window.location.pathname !== '/login') {
          window.location.replace('/login');
        }
      }

      const transformed = onError?.(error, status);

      return Promise.reject(transformed ?? error);
    },
  );

  return api;
}
