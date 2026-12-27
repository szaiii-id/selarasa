import { defineStore } from 'pinia';
import { ref, computed } from 'vue';
import { authApi } from '@/shared/api/authApi';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import type { User, OutletSummary, LoginCredentials } from '@shared/types/auth';
import { useOfflineStore } from '@/features/offline/stores/offlineStore';
import { readValidOfflineSession } from '@/features/offline/db/offlineDb';
import router from '@/router';

export const useAuthStore = defineStore('auth', () => {
  const user = ref<User | null>(null);
  const accessibleOutlets = ref<OutletSummary[]>([]);
  const defaultOutletId = ref<number | null>(null);
  const isLoading = ref<boolean>(false);
  const isSessionChecked = ref<boolean>(false);

  const errorMessage = ref<string | null>(null);
  const validationErrors = ref<Record<string, string[]>>({});

  const isAuthenticated = computed(() => user.value !== null);

  /**
   * Fetches the authenticated user's data to restore session on page refresh.
   * 
   * @returns {Promise<boolean>} True if a valid session exists.
   */
  const fetchUser = async (): Promise<boolean> => {
    try {
      const response = await authApi.getUser();
      const userData = response.data?.data?.user ?? response.data?.data;

      if (!userData) {
        user.value = null;
        return false;
      }

      user.value = userData;

      const accessible = response.data?.data?.accessible_outlets;
      const defaultId = response.data?.data?.default_outlet_id;
      if (Array.isArray(accessible)) accessibleOutlets.value = accessible;
      if (defaultId !== undefined && defaultId !== null) defaultOutletId.value = Number(defaultId);

      return true;
    } catch (error: unknown) {
      const status = isApiError(error) ? error.response?.status : undefined;

      // Network loss / app-shell offline reload: restore the bounded offline
      // session snapshot (<= 24h) instead of kicking the cashier to login.
      if (status === undefined || status >= 500) {
        try {
          const session = await readValidOfflineSession();
          if (session !== null) {
            user.value = session.user;
            accessibleOutlets.value = session.accessible_outlets;
            defaultOutletId.value = session.default_outlet_id;
            return true;
          }
        } catch {
          // fall through to unauthenticated state
        }
      }

      user.value = null;
      return false;
    } finally {
      isSessionChecked.value = true;
    }
  };

  /**
   * Authenticates the user with Smart CSRF check and automatic retry on 419 errors.
   * 
   * @param {LoginCredentials} credentials - The user's login credentials.
   * @returns {Promise<boolean>} True if login is successful.
   */
  const login = async (credentials: LoginCredentials, isRetry: boolean = false): Promise<boolean> => {
    isLoading.value = true;
    errorMessage.value = null;
    validationErrors.value = {}; 
    
    try {
      await authApi.ensureCsrfCookie();

      const response = await authApi.login(credentials);
      const userData = response.data?.data?.user;

      if (!userData) {
        throw new Error('Invalid response structure from server.');
      }

      user.value = userData;
      isSessionChecked.value = true;

      const accessible = response.data?.data?.accessible_outlets;
      const defaultId = response.data?.data?.default_outlet_id;
      if (Array.isArray(accessible)) accessibleOutlets.value = accessible;
      if (defaultId !== undefined && defaultId !== null) defaultOutletId.value = Number(defaultId);

      return true;
    } catch (error: unknown) {
      if (isApiError(error)) {
        const status = error.response?.status;

        if (status === 419 && !isRetry) {
          try {
            await authApi.refreshCsrfCookie();
            return await login(credentials, true);
          } catch {
            errorMessage.value = 'Security session expired. Please try logging in again.';
            return false;
          }
        }

        if (status === 422) {
          validationErrors.value = (error.response?.data as { errors?: Record<string, string[]> })?.errors || {};
          errorMessage.value = null;
        } else if (status === 401 || status === 403) {
          errorMessage.value = (error.response?.data as { message?: string })?.message || 'Authentication failed. Please try again.';
          validationErrors.value = {};
        } else if (error.code === 'ECONNABORTED' || error.message?.includes('timeout')) {
          errorMessage.value = 'Slow network connection. Please check your internet and try again.';
        } else if (!error.response) {
          errorMessage.value = getErrorMessage(error, 'Unable to reach the server. Please check your connection.');
        } else {
          errorMessage.value = getErrorMessage(error, 'An error occurred on the server.');
        }
      } else if (error instanceof Error) {
        if (error.message.includes('timeout')) {
          errorMessage.value = 'Slow network connection. Please check your internet and try again.';
        } else {
          errorMessage.value = error.message;
        }
      } else if (typeof error === 'object' && error !== null && (error as { code?: string }).code === 'ECONNABORTED') {
        errorMessage.value = 'Slow network connection. Please check your internet and try again.';
      } else {
        errorMessage.value = 'An error occurred on the server.';
      }
      
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  /**
   * Clears the validation error for a specific field.
   * 
   * @param {string} field - The name of the form field.
   */
  const clearError = (field: string) => {
    if (validationErrors.value[field]) {
      const updatedErrors = { ...validationErrors.value };
      delete updatedErrors[field];
      validationErrors.value = updatedErrors;
    }
    errorMessage.value = null;
  };

  /**
   * Clears the user session on the server and local state.
   */
  const logout = async (): Promise<void> => {
    const offlineStore = useOfflineStore();
    if (offlineStore.hasUnsyncedOutbox) {
      offlineStore.openGuard('Logout / Ganti Outlet');
      return;
    }

    isLoading.value = true;
    errorMessage.value = null;

    try {
      const controller = new AbortController();
      const timeoutId = setTimeout(() => controller.abort(), 2000);

      await authApi.logout({ signal: controller.signal });

      clearTimeout(timeoutId);
    } catch (error: unknown) {
      const message = error instanceof Error ? error.message : String(error);
      console.warn('Server logout delayed or disconnected. Proceeding with local redirect:', message);
    } finally {
      user.value = null;
      isSessionChecked.value = true;
      isLoading.value = false;

      router.replace({ name: 'Login' });
    }
  };

  return { 
    user,
    accessibleOutlets,
    defaultOutletId,
    isAuthenticated,
    isLoading, 
    isSessionChecked,
    errorMessage, 
    validationErrors,
    clearError,
    fetchUser,
    login, 
    logout 
  };
});