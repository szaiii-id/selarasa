import api from '@/shared/api/axios';
import type {
  KdsExpoPayload,
  KdsStation,
  KdsTicket,
  KdsTicketListFilters,
  KdsTicketsPayload,
} from '@shared/types/kds';

const outletHeaders = (outletId?: number | null): Record<string, string> =>
  outletId === undefined || outletId === null
    ? {}
    : { 'X-Outlet-Id': String(outletId) };

/**
 * POS KDS display endpoints (PRD-SR-KDS-001 v1.1). These routes do not
 * require a cashier shift; the outlet comes from X-Outlet-Id or the user's
 * active assignment.
 */
export const kdsApi = {
  getStations(outletId?: number | null) {
    return api.get<{ data: KdsStation[] }>('/pos/kds/stations', {
      headers: outletHeaders(outletId),
    });
  },

  getTickets(filters: KdsTicketListFilters = {}, outletId?: number | null) {
    return api.get<{ data: KdsTicketsPayload }>('/pos/kds/tickets', {
      params: filters,
      headers: outletHeaders(outletId),
    });
  },

  getExpo(
    filters: { scope?: 'active' | 'history'; updated_after?: string } = {},
    outletId?: number | null,
  ) {
    return api.get<{ data: KdsExpoPayload }>('/pos/kds/expo', {
      params: filters,
      headers: outletHeaders(outletId),
    });
  },

  updateItemStatus(
    ticketId: number,
    itemId: number,
    payload: { status: 'in_progress' | 'ready'; expected_version: number },
    outletId?: number | null,
  ) {
    return api.post<{ data: KdsTicket }>(
      `/pos/kds/tickets/${ticketId}/items/${itemId}/status`,
      payload,
      { headers: outletHeaders(outletId) },
    );
  },

  ticketAction(
    ticketId: number,
    payload: { action: 'start_all' | 'ready_all' | 'bump' | 'recall'; expected_version: number },
    outletId?: number | null,
  ) {
    return api.post<{ data: KdsTicket }>(`/pos/kds/tickets/${ticketId}/status`, payload, {
      headers: outletHeaders(outletId),
    });
  },

  ackVoid(
    ticketId: number,
    itemId: number,
    payload: { expected_version: number },
    outletId?: number | null,
  ) {
    return api.post<{ data: KdsTicket }>(
      `/pos/kds/tickets/${ticketId}/items/${itemId}/ack-void`,
      payload,
      { headers: outletHeaders(outletId) },
    );
  },

  bumpGroup(
    payload: { source_group_key: string; expected_versions: Record<string, number> },
    outletId?: number | null,
  ) {
    return api.post<{ data: KdsTicket[] }>('/pos/kds/expo/bump-group', payload, {
      headers: outletHeaders(outletId),
    });
  },
};
