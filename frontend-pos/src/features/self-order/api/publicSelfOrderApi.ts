import publicSelfOrderClient from './publicSelfOrderClient';
import type {
  SelfOrderMenu,
  SelfOrderPricing,
  SelfOrderQuotePayload,
  SelfOrderQuoteResponse,
  SelfOrderRequest,
  SelfOrderSubmitData,
  SelfOrderSubmitPayload,
} from '../types/selfOrder';

const tokenPath = (token: string): string => `/public/self-order/${encodeURIComponent(token)}`;

interface ApiEnvelope<T> {
  data: T;
}

export const publicSelfOrderApi = {
  getMenu(token: string) {
    return publicSelfOrderClient.get<ApiEnvelope<SelfOrderMenu>>(`${tokenPath(token)}/menu`);
  },

  quote(token: string, payload: SelfOrderQuotePayload) {
    return publicSelfOrderClient.post<ApiEnvelope<SelfOrderQuoteResponse>>(
      `${tokenPath(token)}/quote`,
      payload,
    );
  },

  submit(token: string, payload: SelfOrderSubmitPayload, idempotencyKey: string) {
    return publicSelfOrderClient.post<ApiEnvelope<SelfOrderSubmitData>>(
      `${tokenPath(token)}/requests`,
      payload,
      { headers: { 'Idempotency-Key': idempotencyKey } },
    );
  },

  getRequest(token: string, trackingToken: string) {
    return publicSelfOrderClient.get<ApiEnvelope<SelfOrderRequest>>(
      `${tokenPath(token)}/requests/${encodeURIComponent(trackingToken)}`,
    );
  },

  cancelRequest(token: string, trackingToken: string) {
    return publicSelfOrderClient.post<ApiEnvelope<SelfOrderRequest>>(
      `${tokenPath(token)}/requests/${encodeURIComponent(trackingToken)}/cancel`,
    );
  },
};

export interface SelfOrderErrorShape {
  status?: number;
  code?: string | null;
  message?: string | null;
  pricing?: Partial<SelfOrderPricing>;
  errors?: Record<string, string[]>;
}
