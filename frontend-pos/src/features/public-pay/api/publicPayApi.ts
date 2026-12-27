import publicPayClient from './publicPayClient';
import type {
  PublicPaymentIntentResponse,
  PublicPaymentLinkResponse,
  RemotePaymentMethod,
} from '@shared/types/payment';

const tokenPath = (token: string): string => `/public/pay/${encodeURIComponent(token)}`;

export const publicPayApi = {
  getLink(token: string) {
    return publicPayClient.get<PublicPaymentLinkResponse>(tokenPath(token));
  },

  initiateIntent(
    token: string,
    payload: { channel: RemotePaymentMethod; provider?: string | null },
    idempotencyKey: string,
  ) {
    return publicPayClient.post<PublicPaymentIntentResponse>(
      `${tokenPath(token)}/intents`,
      payload,
      { headers: { 'Idempotency-Key': idempotencyKey } },
    );
  },

  getIntent(token: string, uuid: string) {
    return publicPayClient.get<PublicPaymentIntentResponse>(
      `${tokenPath(token)}/intents/${encodeURIComponent(uuid)}`,
    );
  },

  refreshIntent(token: string, uuid: string) {
    return publicPayClient.post<PublicPaymentIntentResponse>(
      `${tokenPath(token)}/intents/${encodeURIComponent(uuid)}/refresh`,
    );
  },

  cancelIntent(token: string, uuid: string) {
    return publicPayClient.post<PublicPaymentIntentResponse>(
      `${tokenPath(token)}/intents/${encodeURIComponent(uuid)}/cancel`,
    );
  },
};
