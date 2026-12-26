import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { kdsApi } from '../api/kdsApi';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import { useAuthStore } from '@/shared/stores/authStore';
import { useShiftStore } from '@/features/shift/stores/shiftStore';
import { ACTIVE_TICKET_STATUSES, isTicketActive } from '../utils/kdsFormat';
import type {
  KdsAllDayCount,
  KdsExpoGroup,
  KdsStation,
  KdsTicket,
  KdsTicketItem,
} from '@shared/types/kds';

export const KDS_STATION_STORAGE_KEY = 'selarasa.kds.stationId';
export const KDS_POLL_INTERVAL_MS = 3000;

export type KdsView = 'board' | 'expo';
export type KdsScope = 'active' | 'history';

const STORAGE_KEY = KDS_STATION_STORAGE_KEY;

const readStoredStationId = (): number | null => {
  try {
    if (typeof window === 'undefined' || !window.localStorage) return null;
    const raw = window.localStorage.getItem(STORAGE_KEY);
    if (raw === null || raw.trim() === '') return null;
    const parsed = Number(raw);
    return Number.isFinite(parsed) && parsed > 0 ? parsed : null;
  } catch {
    return null;
  }
};

const persistStationId = (stationId: number | null): void => {
  try {
    if (typeof window === 'undefined' || !window.localStorage) return;
    if (stationId === null) {
      window.localStorage.removeItem(STORAGE_KEY);
    } else {
      window.localStorage.setItem(STORAGE_KEY, String(stationId));
    }
  } catch {
    // Storage may be blocked in kiosk/private mode.
  }
};

const mergeTickets = (
  current: KdsTicket[],
  updated: KdsTicket[],
  removedIds: number[],
): KdsTicket[] => {
  const map = new Map<number, KdsTicket>(current.map((ticket) => [ticket.id, ticket]));
  for (const id of removedIds) {
    map.delete(id);
  }
  for (const ticket of updated) {
    if (isTicketActive(ticket)) {
      map.set(ticket.id, ticket);
    } else {
      map.delete(ticket.id);
    }
  }
  return [...map.values()].sort((a, b) => {
    const aTime = a.created_at ? new Date(a.created_at).getTime() : 0;
    const bTime = b.created_at ? new Date(b.created_at).getTime() : 0;
    if (aTime !== bTime) return aTime - bTime;
    return a.id - b.id;
  });
};

export const useKdsStore = defineStore('kds', () => {
  const authStore = useAuthStore();
  const shiftStore = useShiftStore();

  const stations = ref<KdsStation[]>([]);
  const tickets = ref<KdsTicket[]>([]);
  const expoGroups = ref<KdsExpoGroup[]>([]);
  const allDayCounts = ref<KdsAllDayCount[]>([]);
  const selectedStationId = ref<number | null>(readStoredStationId());
  const view = ref<KdsView>('board');
  const scope = ref<KdsScope>('active');
  const serverTime = ref<string | null>(null);
  const lastSyncedAt = ref<string | null>(null);
  const fullSync = ref(true);
  const isLoading = ref(false);
  const isSyncing = ref(false);
  const isMutating = ref(false);
  const errorMessage = ref<string | null>(null);
  const actionMessage = ref<string | null>(null);
  const validationErrors = ref<Record<string, string[]>>({});

  const outletId = computed<number | null>(
    () =>
      shiftStore.currentShift?.outlet_id ??
      authStore.defaultOutletId ??
      authStore.accessibleOutlets[0]?.id ??
      null,
  );

  const outlets = computed(() => authStore.accessibleOutlets);
  const activeOutlet = computed(
    () => outlets.value.find((outlet) => outlet.id === outletId.value) ?? null,
  );

  const productionStations = computed(() =>
    stations.value.filter(
      (station) =>
        station.is_active && (station.role === 'kitchen' || station.role === 'bar'),
    ),
  );

  const selectedStation = computed(
    () => stations.value.find((station) => station.id === selectedStationId.value) ?? null,
  );

  const role = computed(() => authStore.user?.role ?? '');
  const canMutate = computed(() =>
    role.value === 'admin' || role.value === 'manager' || role.value === 'kitchen',
  );
  const isReadOnly = computed(() => !canMutate.value);

  const clearFeedback = (): void => {
    errorMessage.value = null;
    actionMessage.value = null;
    validationErrors.value = {};
  };

  const errorText = (data: { code?: string; message?: string } | undefined, fallback: string): string => {
    switch (data?.code) {
      case 'version_conflict':
        return 'Tiket sudah berubah di perangkat lain. Memuat ulang data terbaru...';
      case 'void_ack_required':
        return 'Terima semua void terlebih dahulu sebelum bump tiket.';
      case 'kds_items_not_ready':
        return 'Semua item aktif harus Siap sebelum tiket di-bump.';
      case 'kds_invalid_state':
      case 'kds_recall_window_expired':
        return data.message ?? fallback;
      case 'outlet_inactive':
        return 'Outlet nonaktif. Layar KDS hanya dapat dibaca.';
      default:
        return data?.message ?? fallback;
    }
  };

  const handleError = (error: unknown, fallback: string): void => {
    validationErrors.value = {};
    if (isApiError(error)) {
      const data = error.response?.data as
        | { code?: string; message?: string; errors?: Record<string, string[]> }
        | undefined;
      if (error.response?.status === 422 && data?.errors) {
        validationErrors.value = data.errors;
        errorMessage.value = data.message ?? fallback;
        return;
      }
      if (error.response?.status === 403) {
        errorMessage.value = 'Mode baca saja: role Anda tidak dapat mengubah tiket KDS.';
        return;
      }
      errorMessage.value = errorText(data, fallback);
      return;
    }
    errorMessage.value = getErrorMessage(error, fallback);
  };

  const loadStations = async (): Promise<boolean> => {
    try {
      const response = await kdsApi.getStations(outletId.value);
      stations.value = response.data.data;
      if (
        selectedStationId.value !== null &&
        !productionStations.value.some((station) => station.id === selectedStationId.value)
      ) {
        selectedStationId.value = null;
        persistStationId(null);
      }
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal memuat stasiun KDS.');
      return false;
    }
  };

  const setSelectedStation = (stationId: number | null): void => {
    selectedStationId.value = stationId;
    persistStationId(stationId);
    fullSync.value = true;
  };

  const setView = (next: KdsView): void => {
    if (view.value === next) return;
    view.value = next;
    clearFeedback();
  };

  const setScope = (next: KdsScope): void => {
    if (scope.value === next) return;
    scope.value = next;
    fullSync.value = true;
    tickets.value = [];
    clearFeedback();
  };

  const fetchTickets = async (options: { reset?: boolean } = {}): Promise<boolean> => {
    const reset = options.reset ?? fullSync.value;
    isSyncing.value = true;

    try {
      if (scope.value === 'history') {
        const response = await kdsApi.getTickets(
          {
            scope: 'history',
            ...(selectedStationId.value !== null ? { station_id: selectedStationId.value } : {}),
            limit: 100,
          },
          outletId.value,
        );
        const payload = response.data.data;
        tickets.value = payload.tickets;
        allDayCounts.value = payload.all_day_counts;
        serverTime.value = payload.server_time;
        lastSyncedAt.value = payload.server_time;
        fullSync.value = false;
        return true;
      }

      const response = await kdsApi.getTickets(
        {
          scope: 'active',
          ...(selectedStationId.value !== null ? { station_id: selectedStationId.value } : {}),
          ...(reset || !serverTime.value ? {} : { updated_after: serverTime.value }),
          limit: 100,
        },
        outletId.value,
      );
      const payload = response.data.data;

      if (reset || payload.full_sync) {
        tickets.value = payload.tickets.filter(isTicketActive).sort((a, b) => {
          const aTime = a.created_at ? new Date(a.created_at).getTime() : 0;
          const bTime = b.created_at ? new Date(b.created_at).getTime() : 0;
          return aTime !== bTime ? aTime - bTime : a.id - b.id;
        });
      } else {
        tickets.value = mergeTickets(tickets.value, payload.tickets, payload.removed_ticket_ids);
      }

      allDayCounts.value = payload.all_day_counts;
      serverTime.value = payload.server_time;
      lastSyncedAt.value = payload.server_time;
      fullSync.value = false;
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal memuat tiket KDS.');
      return false;
    } finally {
      isSyncing.value = false;
    }
  };

  const fetchExpo = async (): Promise<boolean> => {
    isSyncing.value = true;
    try {
      const response = await kdsApi.getExpo(
        { scope: scope.value },
        outletId.value,
      );
      const payload = response.data.data;
      expoGroups.value = payload.groups;
      serverTime.value = payload.server_time;
      lastSyncedAt.value = payload.server_time;
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal memuat layar Expo KDS.');
      return false;
    } finally {
      isSyncing.value = false;
    }
  };

  const refresh = async (options: { reset?: boolean } = {}): Promise<boolean> => {
    if (view.value === 'expo') {
      const [expoOk, ticketsOk] = await Promise.all([
        fetchExpo(),
        fetchTickets({ reset: scope.value === 'history' ? true : options.reset }),
      ]);
      return expoOk && ticketsOk;
    }
    return fetchTickets(options);
  };

  const init = async (): Promise<void> => {
    isLoading.value = true;
    clearFeedback();
    fullSync.value = true;
    try {
      await loadStations();
      await refresh({ reset: true });
    } finally {
      isLoading.value = false;
    }
  };

  const upsertTicket = (updated: KdsTicket): void => {
    if (view.value !== 'board') return;
    if (scope.value === 'history') {
      tickets.value = tickets.value.map((ticket) =>
        ticket.id === updated.id ? updated : ticket,
      );
      return;
    }
    if (!ACTIVE_TICKET_STATUSES.includes(updated.status)) {
      tickets.value = tickets.value.filter((ticket) => ticket.id !== updated.id);
      return;
    }
    tickets.value = mergeTickets(tickets.value, [updated], []);
  };

  const runMutation = async (
    operation: () => Promise<KdsTicket>,
    fallback: string,
  ): Promise<boolean> => {
    if (isReadOnly.value) {
      errorMessage.value = 'Mode baca saja: role Anda tidak dapat mengubah tiket KDS.';
      return false;
    }
    isMutating.value = true;
    clearFeedback();
    try {
      const updated = await operation();
      upsertTicket(updated);
      if (view.value === 'expo' && scope.value === 'active') {
        await fetchExpo();
      }
      return true;
    } catch (error: unknown) {
      handleError(error, fallback);
      await refresh({ reset: true });
      return false;
    } finally {
      isMutating.value = false;
    }
  };

  const updateItemStatus = async (
    ticket: KdsTicket,
    item: KdsTicketItem,
    status: 'in_progress' | 'ready',
  ): Promise<boolean> => {
    const current = tickets.value.find((row) => row.id === ticket.id) ?? ticket;
    return runMutation(
      async () =>
        (
          await kdsApi.updateItemStatus(
            ticket.id,
            item.id,
            { status, expected_version: current.version },
            outletId.value,
          )
        ).data.data,
      'Gagal memperbarui status item KDS.',
    );
  };

  const ticketAction = async (
    ticket: KdsTicket,
    action: 'start_all' | 'ready_all' | 'bump' | 'recall',
  ): Promise<boolean> => {
    const current = tickets.value.find((row) => row.id === ticket.id) ?? ticket;
    return runMutation(
      async () =>
        (
          await kdsApi.ticketAction(
            ticket.id,
            { action, expected_version: current.version },
            outletId.value,
          )
        ).data.data,
      'Gagal memperbarui tiket KDS.',
    );
  };

  const ackVoid = async (ticket: KdsTicket, item: KdsTicketItem): Promise<boolean> => {
    const current = tickets.value.find((row) => row.id === ticket.id) ?? ticket;
    return runMutation(
      async () =>
        (
          await kdsApi.ackVoid(
            ticket.id,
            item.id,
            { expected_version: current.version },
            outletId.value,
          )
        ).data.data,
      'Gagal menerima void item KDS.',
    );
  };

  const bumpGroup = async (group: KdsExpoGroup): Promise<boolean> => {
    if (isReadOnly.value) {
      errorMessage.value = 'Mode baca saja: role Anda tidak dapat mengubah tiket KDS.';
      return false;
    }

    const expectedVersions: Record<string, number> = {};
    for (const ticket of group.tickets) {
      const current = tickets.value.find((row) => row.id === ticket.id) ?? ticket;
      expectedVersions[String(ticket.id)] = current.version;
    }

    isMutating.value = true;
    clearFeedback();
    try {
      await kdsApi.bumpGroup(
        {
          source_group_key: group.source_group_key,
          expected_versions: expectedVersions,
        },
        outletId.value,
      );
      await refresh({ reset: true });
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal bump grup tiket KDS.');
      await refresh({ reset: true });
      return false;
    } finally {
      isMutating.value = false;
    }
  };

  return {
    stations,
    productionStations,
    selectedStation,
    selectedStationId,
    tickets,
    expoGroups,
    allDayCounts,
    view,
    scope,
    serverTime,
    lastSyncedAt,
    fullSync,
    isLoading,
    isSyncing,
    isMutating,
    errorMessage,
    actionMessage,
    validationErrors,
    outletId,
    activeOutlet,
    role,
    canMutate,
    isReadOnly,
    clearFeedback,
    loadStations,
    setSelectedStation,
    setView,
    setScope,
    fetchTickets,
    fetchExpo,
    refresh,
    init,
    updateItemStatus,
    ticketAction,
    ackVoid,
    bumpGroup,
  };
});
