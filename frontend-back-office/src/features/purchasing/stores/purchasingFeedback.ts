import { ref } from 'vue';
import { parsePurchasingError } from '../utils/purchasingError';

export const usePurchasingFeedback = () => {
  const errorMessage = ref<string | null>(null);
  const errorCode = ref<string | null>(null);
  const validationErrors = ref<Record<string, string[]>>({});

  const clearErrors = (): void => {
    errorMessage.value = null;
    errorCode.value = null;
    validationErrors.value = {};
  };

  const handleError = (error: unknown, fallback: string): void => {
    const info = parsePurchasingError(error, fallback);
    errorMessage.value = info.message;
    errorCode.value = info.code;
    validationErrors.value = info.errors;
  };

  return {
    errorMessage,
    errorCode,
    validationErrors,
    clearErrors,
    handleError,
  };
};
