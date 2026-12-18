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

/**
 * Type guard for axios-like errors (real AxiosError or plain mock objects with a response).
 * Kept for store status/validation narrowing; getErrorMessage implements the message precedence.
 */
export function isApiError(error: unknown): error is ApiErrorLike {
  return isAxiosError(error) || (typeof error === 'object' && error !== null && 'response' in error);
}

export function getErrorMessage(error: unknown, fallback: string): string {
  if (isAxiosError<ApiErrorPayload>(error)) {
    return error.response?.data?.message || fallback;
  }
  if (isApiError(error)) {
    return error.response?.data?.message || fallback;
  }
  if (error instanceof Error) return error.message || fallback;
  return fallback;
}
