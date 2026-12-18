import { isAxiosError } from 'axios';

interface ApiErrorPayload {
  message?: string;
  errors?: Record<string, string[]>;
}

export interface ApiErrorLike {
  response?: {
    status?: number;
    data?: ApiErrorPayload;
    headers?: Record<string, unknown>;
  };
  code?: string;
  message?: string;
}

export function isApiError(error: unknown): error is ApiErrorLike {
  return isAxiosError(error) || (typeof error === 'object' && error !== null && 'response' in error);
}

export function getErrorMessage(error: unknown, fallback: string): string {
  if (isApiError(error)) {
    const message = error.response?.data?.message;
    if (message) return message;
    if (typeof error.message === 'string' && error.message) return error.message;
    return fallback;
  }
  return fallback;
}
