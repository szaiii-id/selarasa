import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { isApiError } from '@shared/utils/getErrorMessage';
import type { OrderQuote, CheckoutPaymentLine } from '@shared/types/order';
import type { OutletSummary, User } from '@shared/types/auth';
import { fromMinorUnits, toMinorUnits } from '@shared/utils/money';
import { calculateCashRounding, type CashRoundingMode } from '@shared/utils/paymentRounding';
import { newIdempotencyKey } from '@shared/utils/idempotencyKey';
import type { CartLine } from '@/features/cashier/stores/cartStore';
import type { CashierShift } from '@/features/shift/types/shift';
import { offlineApi } from '../api/offlineApi';
import {
  acquireFallbackLease,
  clearOfflineDatabase,
  nextLocalSequence,
  putOutboxOrder,
  readCatalogCache,
  readDeviceMeta,
  readOutboxOrders,
  readSessionMeta,
  releaseFallbackLease,
  removeOutboxOrder,
  writeCatalogCache,
  writeDeviceMeta,
  writeSessionMeta,
} from '../db/offlineDb';
import {
  buildOfflineOrderItems,
  buildOfflineQuote,
  channelTaxConfig,
  computeOfflineRounding,
  offlinePaymentMethods,
} from '../utils/offlinePricing';
import type {
  OfflineBootstrap,
  OfflineCatalogCache,
  OfflineDeviceMeta,
  OfflineGuardState,
  OfflineOutboxOrder,
  OfflineOrderItemPayload,
  OfflineOrderPaymentPayload,
  OfflineOrderPayload,
  OfflineOverrideState,
  OfflineSessionMeta,
  OfflineSyncOrderResult,
  OfflineSyncResponse,
} from '../types';

const SYNC_BATCH_LIMIT = 25;
const FALLBACK_LEASE_TTL_MS = 30_000;
const HEARTBEAT_INTERVAL_MS = 30_000;
const RETRY_DELAY_MS = 3_000;
const ACTIVE_CHANNEL_STORAGE_KEY = 'selarasa-pos-active-channel';

let fallbackLockHeld = false;
let listenersAttached = false;
let heartbeatTimer: number | null = null;

const formatLocalDate = (date: Date): string =>
  `${date.getFullYear()}${String(date.getMonth() + 1).padStart(2, '0')}${String(date.getDate()).padStart(2, '0')}`;

const trimmedOrNull = (value: string | null | undefined): string | null => {
  if (value === undefined || value === null) return null;
  const trimmed = value.trim();

  return trimmed === '' ? null : trimmed;
};

const errorMessageFrom = (error: unknown, fallback: string): string => {
  if (isApiError(error)) {
    const data = error.response?.data as { message?: string } | undefined;
    if (data?.message) return data.message;
    if (error.response?.status === undefined) {
      return error.code === 'ECONNABORTED'
        ? 'Waktu koneksi habis. Transaksi tetap aman di antrean offline.'
        : 'Koneksi terputus. Transaksi tetap aman di antrean offline.';
    }
  }

  return error instanceof Error ? error.message : fallback;
};

const axiosStatusAndCode = (error: unknown): { status: number | null; code: string | null } => {
  if (!isApiError(error)) return { status: null, code: null };
  const data = error.response?.data as { code?: string } | undefined;

  return { status: error.response?.status ?? null, code: data?.code ?? null };
};

const toSyncPayload = (order: OfflineOutboxOrder): OfflineOrderPayload => ({
  client_order_uuid: order.client_order_uuid,
  offline_ref_number: order.offline_ref_number,
  cashier_shift_id: order.cashier_shift_id,
  cashier_user_id: order.cashier_user_id,
  channel_id: order.channel_id,
  tax_config: order.tax_config,
  rounding_mode: order.rounding_mode,
  device_occurred_at: order.device_occurred_at,
  occurred_at: order.occurred_at,
  catalog_version: order.catalog_version,
  customer_note: order.customer_note,
  subtotal_amount: order.subtotal_amount,
  service_charge_amount: order.service_charge_amount,
  item_tax_amount: order.item_tax_amount,
  service_charge_tax_amount: order.service_charge_tax_amount,
  tax_amount: order.tax_amount,
  rounding_amount: order.rounding_amount,
  grand_total: order.grand_total,
  items: order.items,
  payments: order.payments,
});

export const useOfflineStore = defineStore('offline', () => {
  let retryTimer: number | null = null;

  const clearRetryTimer = (): void => {
    if (retryTimer !== null && typeof window !== 'undefined') {
      window.clearTimeout(retryTimer);
      retryTimer = null;
    }
  };

  const scheduleRetry = (): void => {
    if (retryTimer !== null || typeof window === 'undefined') return;
    if (outbox.value.filter((order) => order.status === 'pending' || order.status === 'failed_retryable').length === 0) {
      return;
    }

    retryTimer = window.setTimeout(() => {
      retryTimer = null;

      if (outbox.value.some((order) => order.status === 'pending' || order.status === 'failed_retryable')) {
        // Probe optimistically: the browser may keep navigator.onLine true
        // even while Playwright/OS network is offline, or false after reload.
        isOnline.value = true;
        void syncOutbox();
      }
    }, RETRY_DELAY_MS);
  };

  const device = ref<OfflineDeviceMeta | null>(null);
  const bootstrap = ref<OfflineBootstrap | null>(null);
  const catalogCache = ref<OfflineCatalogCache | null>(null);
  const sessionMeta = ref<OfflineSessionMeta | null>(null);
  const outbox = ref<OfflineOutboxOrder[]>([]);

  const isOnline = ref<boolean>(
    typeof navigator === 'undefined' ? true : navigator.onLine !== false,
  );
  const isInitialized = ref(false);
  const isSyncing = ref(false);
  const isBootstrapping = ref(false);
  const lastSyncAt = ref<string | null>(null);
  const lastSyncError = ref<string | null>(null);
  const lastBootstrapError = ref<string | null>(null);
  const lastSyncedResults = ref<OfflineSyncOrderResult[]>([]);
  const overrideState = ref<OfflineOverrideState | null>(null);
  const guardState = ref<OfflineGuardState | null>(null);
  const panelOpen = ref(false);
  const storagePersisted = ref(false);

  const isOffline = computed(() => !isOnline.value);
  const pendingCount = computed(() => outbox.value.length);
  const syncableOrders = computed(() =>
    outbox.value
      .filter((order) => order.status === 'pending' || order.status === 'failed_retryable')
      .sort((a, b) => a.local_seq - b.local_seq),
  );
  const syncableCount = computed(() => syncableOrders.value.length);
  const hasUnsyncedOutbox = computed(() => outbox.value.length > 0);
  const clockOffsetMs = computed(() => catalogCache.value?.clock_offset_ms ?? 0);
  const catalogVersion = computed(() => bootstrap.value?.catalog_version ?? null);
  const isSessionValid = computed(() => {
    const meta = sessionMeta.value;
    if (meta === null || meta.cashier_shift === null) return false;

    return Date.parse(meta.expires_at) > Date.now();
  });
  const statusKey = computed<'online' | 'offline' | 'syncing' | 'error'>(() => {
    if (isSyncing.value) return 'syncing';
    if (!isOnline.value) return 'offline';
    if (lastSyncError.value !== null && syncableCount.value > 0) return 'error';
    if (syncableCount.value > 0) return 'offline';
    return 'online';
  });

  const refreshFromStorage = async (): Promise<void> => {
    const [storedDevice, storedCache, storedSession, storedOutbox] = await Promise.all([
      readDeviceMeta(),
      readCatalogCache(),
      readSessionMeta(),
      readOutboxOrders(),
    ]);

    device.value = storedDevice ?? null;
    bootstrap.value = storedCache?.bootstrap ?? null;
    catalogCache.value = storedCache ?? null;
    sessionMeta.value = storedSession ?? null;
    outbox.value = storedOutbox;
    storagePersisted.value = storedCache?.storage_persisted ?? false;
  };

  const setOnline = (value: boolean): void => {
    isOnline.value = value;
  };

  const rememberActiveChannel = (channelId: number): void => {
    try {
      if (typeof localStorage !== 'undefined') {
        localStorage.setItem(ACTIVE_CHANNEL_STORAGE_KEY, String(channelId));
      }
    } catch {
      // Storage may be unavailable in private mode.
    }
  };

  const requestPersistence = async (): Promise<boolean> => {
    try {
      const storage = navigator.storage as (StorageManager & { persist?: () => Promise<boolean> }) | undefined;
      if (storage !== undefined && typeof storage.persist === 'function') {
        return await storage.persist();
      }
    } catch {
      // Best-effort only.
    }

    return false;
  };

  const writeSession = async (params: {
    user: User;
    accessibleOutlets: OutletSummary[];
    defaultOutletId: number | null;
    outlet: OfflineBootstrap['outlet'] | null;
    shift: CashierShift | null;
    lastOnlineVerifiedAt: string;
    maxHours: number;
  }): Promise<void> => {
    const lastVerifiedMs = Date.parse(params.lastOnlineVerifiedAt);
    const session: OfflineSessionMeta = {
      key: 'session',
      user: params.user,
      accessible_outlets: params.accessibleOutlets,
      default_outlet_id: params.defaultOutletId,
      outlet: params.outlet,
      cashier_shift: params.shift,
      last_online_verified_at: params.lastOnlineVerifiedAt,
      expires_at: new Date(lastVerifiedMs + params.maxHours * 60 * 60 * 1000).toISOString(),
    };

    await writeSessionMeta(session);
    sessionMeta.value = session;
  };

  const markOnlineVerified = async (): Promise<void> => {
    if (sessionMeta.value === null) return;
    const nowIso = new Date().toISOString();
    const maxHours = bootstrap.value?.offline_session_max_hours ?? 24;
    const updated: OfflineSessionMeta = {
      ...sessionMeta.value,
      last_online_verified_at: nowIso,
      expires_at: new Date(Date.parse(nowIso) + maxHours * 60 * 60 * 1000).toISOString(),
    };
    await writeSessionMeta(updated);
    sessionMeta.value = updated;
  };

  /**
   * Register the browser profile (once per UUID) and cache the zero-cost
   * bootstrap snapshot + offline session metadata.
   */
  const registerAndBootstrap = async (params: {
    user: User;
    accessibleOutlets: OutletSummary[];
    defaultOutletId: number | null;
    shift: CashierShift | null;
  }): Promise<OfflineBootstrap | null> => {
    if (isBootstrapping.value) return bootstrap.value;
    isBootstrapping.value = true;
    lastBootstrapError.value = null;

    try {
      let meta = (await readDeviceMeta()) ?? {
        key: 'device' as const,
        device_uuid: newIdempotencyKey(),
        local_seq: 0,
      };

      await writeDeviceMeta(meta);
      const deviceResponse = await offlineApi.registerDevice({ device_uuid: meta.device_uuid });
      const registered = deviceResponse.data.data;
      meta = {
        ...meta,
        device_id: registered.id,
        device_code: registered.device_code,
        label: registered.label,
        last_catalog_version: registered.last_catalog_version ?? meta.last_catalog_version ?? null,
      };
      await writeDeviceMeta(meta);
      device.value = meta;

      const response = await offlineApi.bootstrap(meta.device_uuid);
      const snapshot = response.data.data;
      const nowMs = Date.now();
      const serverMs = Date.parse(snapshot.server_time);
      const clockOffset = Number.isFinite(serverMs) ? serverMs - nowMs : 0;
      const persisted = await requestPersistence();
      const nowIso = new Date(nowMs).toISOString();

      const cache: OfflineCatalogCache = {
        key: 'catalog',
        bootstrap: snapshot,
        clock_offset_ms: clockOffset,
        cached_at: nowIso,
        last_online_verified_at: nowIso,
        storage_persisted: persisted,
      };
      await writeCatalogCache(cache);
      bootstrap.value = snapshot;
      catalogCache.value = cache;
      storagePersisted.value = persisted;

      meta = {
        ...meta,
        last_catalog_version: snapshot.catalog_version,
      };
      await writeDeviceMeta(meta);
      device.value = meta;

      if (params.shift !== null) {
        await writeSession({
          user: params.user,
          accessibleOutlets: params.accessibleOutlets,
          defaultOutletId: params.defaultOutletId,
          outlet: snapshot.outlet,
          shift: params.shift,
          lastOnlineVerifiedAt: nowIso,
          maxHours: snapshot.offline_session_max_hours,
        });
      }

      return snapshot;
    } catch (error: unknown) {
      lastBootstrapError.value = errorMessageFrom(error, 'Gagal menyiapkan mode offline.');
      return bootstrap.value;
    } finally {
      isBootstrapping.value = false;
    }
  };

  const rememberShift = async (shift: CashierShift): Promise<void> => {
    if (sessionMeta.value !== null) {
      const updated: OfflineSessionMeta = {
        ...sessionMeta.value,
        cashier_shift: shift,
      };
      await writeSessionMeta(updated);
      sessionMeta.value = updated;
      return;
    }

    if (bootstrap.value !== null && device.value?.device_code) {
      // Session details were not captured (e.g. shift opened offline cache);
      // wait for the next online bootstrap.
      return;
    }
  };

  const buildQuote = (channelId: number, lines: CartLine[]): OrderQuote | null => {
    if (bootstrap.value === null) return null;

    return buildOfflineQuote({ bootstrap: bootstrap.value, channelId, lines });
  };

  const enqueueOrder = async (params: {
    quote: OrderQuote;
    lines: CartLine[];
    payments: CheckoutPaymentLine[];
    idempotencyKey: string;
    roundingMode: CashRoundingMode;
  }): Promise<OfflineOutboxOrder> => {
    const snapshot = bootstrap.value;
    const session = sessionMeta.value;
    const shift = session?.cashier_shift ?? null;

    if (snapshot === null || device.value?.device_code == null || session === null || shift === null) {
      throw new Error('Mode offline belum siap. Sinkronkan perangkat saat online terlebih dahulu.');
    }

    if (Date.parse(session.expires_at) <= Date.now()) {
      throw new Error('Sesi offline sudah melewati batas 24 jam. Sambungkan internet untuk memperbarui sesi.');
    }

    const allowedMethods = offlinePaymentMethods(snapshot);
    const payments: OfflineOrderPaymentPayload[] = params.payments.map((line) => {
      if (line.payment_method !== 'cash' && line.payment_method !== 'edc_debit' && line.payment_method !== 'edc_credit') {
        throw new Error('Metode pembayaran ini membutuhkan koneksi internet.');
      }

      if (!allowedMethods.includes(line.payment_method)) {
        throw new Error(`Metode ${line.payment_method} tidak tersedia untuk mode offline.`);
      }

      return {
        payment_method: line.payment_method,
        amount: line.amount,
        cash_received: line.payment_method === 'cash' ? trimmedOrNull(line.cash_received) : null,
        reference_number:
          line.payment_method === 'cash' ? null : trimmedOrNull(line.reference_number ?? line.external_reference),
        issuer_label: line.payment_method === 'cash' ? null : trimmedOrNull(line.issuer_label),
        card_last4: line.payment_method === 'cash' ? null : trimmedOrNull(line.card_last4),
      };
    });

    const rounding = computeOfflineRounding(params.quote.grand_total, payments, params.roundingMode);
    const grandSen = toMinorUnits(params.quote.grand_total);
    const roundingSen = toMinorUnits(rounding.roundingAmount);
    const nonCashSen = payments
      .filter((payment) => payment.payment_method !== 'cash')
      .reduce((sum, payment) => sum + toMinorUnits(payment.amount), 0n);
    const cashLine = payments.find((payment) => payment.payment_method === 'cash');

    if (cashLine !== undefined) {
      const expectedCash = calculateCashRounding(
        fromMinorUnits(grandSen - nonCashSen > 0n ? grandSen - nonCashSen : 0n),
        params.roundingMode,
      );

      if (toMinorUnits(cashLine.amount) !== toMinorUnits(expectedCash.roundedAmount)) {
        throw new Error('Nominal tunai tidak sesuai dengan pembulatan tagihan.');
      }

      if (toMinorUnits(cashLine.cash_received ?? '0') < toMinorUnits(cashLine.amount)) {
        throw new Error('Uang tunai diterima kurang dari tagihan.');
      }
    }

    const paidSen = payments.reduce((sum, payment) => sum + toMinorUnits(payment.amount), 0n);

    if (paidSen !== grandSen + roundingSen) {
      throw new Error('Total pembayaran tidak sesuai dengan tagihan.');
    }

    const { device: updatedDevice, sequence } = await nextLocalSequence();
    const deviceCode = updatedDevice.device_code ?? device.value.device_code;
    const deviceNow = new Date();
    const correctedNow = new Date(deviceNow.getTime() + clockOffsetMs.value);
    const channel = snapshot.channels.find((item) => item.id === params.quote.channel.id);
    const taxConfig = channelTaxConfig(snapshot, params.quote.channel.id);
    const items: OfflineOrderItemPayload[] = buildOfflineOrderItems({
      bootstrap: snapshot,
      channelId: params.quote.channel.id,
      quote: params.quote,
      lines: params.lines,
    });
    const datePart = formatLocalDate(correctedNow);
    const offlineRef = `OFF-${deviceCode}-${datePart}-${String(sequence).padStart(4, '0')}`;

    const order: OfflineOutboxOrder = {
      client_order_uuid: params.idempotencyKey,
      offline_ref_number: offlineRef,
      cashier_shift_id: shift.id,
      cashier_user_id: shift.user_id,
      channel_id: params.quote.channel.id,
      tax_config: {
        tax_rate_percent: taxConfig.tax_rate_percent,
        service_charge_rate_percent: taxConfig.service_charge_rate_percent,
        tax_inclusive: taxConfig.tax_inclusive,
        service_charge_taxable: taxConfig.service_charge_taxable,
      },
      rounding_mode: params.roundingMode,
      device_occurred_at: deviceNow.toISOString(),
      occurred_at: correctedNow.toISOString(),
      catalog_version: snapshot.catalog_version,
      customer_note: null,
      subtotal_amount: params.quote.subtotal_amount,
      service_charge_amount: params.quote.service_charge_amount,
      item_tax_amount: params.quote.item_tax_amount,
      service_charge_tax_amount: params.quote.service_charge_tax_amount,
      tax_amount: params.quote.tax_amount,
      rounding_amount: rounding.roundingAmount,
      grand_total: params.quote.grand_total,
      items,
      payments,
      status: 'pending',
      local_seq: sequence,
      created_at: deviceNow.toISOString(),
      last_attempt_at: null,
      last_error: null,
      sync_attempts: 0,
      channel_name: channel?.name ?? params.quote.channel.name,
      channel_code: channel?.code ?? params.quote.channel.code,
      tax_inclusive: taxConfig.tax_inclusive,
    };

    await putOutboxOrder(order);
    device.value = updatedDevice;
    outbox.value = [...outbox.value.filter((item) => item.client_order_uuid !== order.client_order_uuid), order].sort(
      (a, b) => a.local_seq - b.local_seq,
    );

    return order;
  };

  const markAttemptFailed = async (orders: OfflineOutboxOrder[], message: string): Promise<void> => {
    const nowIso = new Date().toISOString();
    const updatedByUuid = new Map<string, OfflineOutboxOrder>();

    for (const order of orders) {
      const updated: OfflineOutboxOrder = {
        ...order,
        status: 'failed_retryable',
        last_attempt_at: nowIso,
        last_error: message,
        sync_attempts: order.sync_attempts + 1,
      };
      await putOutboxOrder(updated);
      updatedByUuid.set(order.client_order_uuid, updated);
    }

    outbox.value = outbox.value
      .map((order) => updatedByUuid.get(order.client_order_uuid) ?? order)
      .sort((a, b) => a.local_seq - b.local_seq);
  };

  const applySyncResponse = async (
    batch: OfflineOutboxOrder[],
    response: OfflineSyncResponse,
    wasOverride: boolean,
  ): Promise<{ synced: number; results: OfflineSyncOrderResult[] }> => {
    const byUuid = new Map(batch.map((order) => [order.client_order_uuid, order]));
    const syncedUuids: string[] = [];
    const nowIso = new Date().toISOString();
    let syncedCount = 0;

    for (const result of response.results ?? []) {
      const order = byUuid.get(result.client_order_uuid);
      if (order === undefined) continue;

      if (
        result.status === 'synced' ||
        result.status === 'synced_with_review' ||
        result.status === 'already_synced'
      ) {
        await removeOutboxOrder(order.client_order_uuid);
        syncedUuids.push(order.client_order_uuid);
        syncedCount++;
        continue;
      }

      if (result.status === 'rejected_validation') {
        const errorsText = result.errors !== undefined ? JSON.stringify(result.errors) : '';
        const updated: OfflineOutboxOrder = {
          ...order,
          status: 'rejected_validation',
          last_attempt_at: nowIso,
          last_error: [result.message ?? 'Validasi offline ditolak.', errorsText].filter(Boolean).join(' '),
          sync_attempts: order.sync_attempts + 1,
        };
        await putOutboxOrder(updated);
        outbox.value = outbox.value.map((item) =>
          item.client_order_uuid === updated.client_order_uuid ? updated : item,
        );
      }
    }

    if (syncedUuids.length > 0) {
      const set = new Set(syncedUuids);
      outbox.value = outbox.value.filter((order) => !set.has(order.client_order_uuid));
      lastSyncAt.value = nowIso;
      await markOnlineVerified();
    }

    if (wasOverride && syncedCount > 0) {
      overrideState.value = null;
    }

    if (outbox.value.length === 0) {
      lastSyncError.value = null;
      overrideState.value = null;
    }

    lastSyncedResults.value = response.results ?? [];

    return { synced: syncedCount, results: response.results ?? [] };
  };

  const performSync = async (options: { adminOverride?: boolean; overrideReason?: string }): Promise<{
    synced: number;
    skipped?: boolean;
    results?: OfflineSyncOrderResult[];
    error?: string;
  }> => {
    const batch = syncableOrders.value.slice(0, SYNC_BATCH_LIMIT);
    if (batch.length === 0) return { synced: 0 };

    if (device.value === null) {
      lastSyncError.value = 'Perangkat offline belum terdaftar.';
      await markAttemptFailed(batch, lastSyncError.value);
      return { synced: 0, error: lastSyncError.value };
    }

    if (!isOnline.value) {
      return { synced: 0, skipped: true };
    }

    isSyncing.value = true;
    lastSyncError.value = null;

    try {
      const payload: {
        device_uuid: string;
        orders: OfflineOrderPayload[];
        admin_override?: boolean;
        override_reason?: string;
      } = {
        device_uuid: device.value.device_uuid,
        orders: batch.map(toSyncPayload),
      };

      if (options.adminOverride === true) {
        payload.admin_override = true;
        payload.override_reason = options.overrideReason ?? '';
      }

      const response = await offlineApi.syncOrders(payload);
      return await applySyncResponse(batch, response.data.data, options.adminOverride === true);
    } catch (error: unknown) {
      const { status, code } = axiosStatusAndCode(error);
      const message = errorMessageFrom(error, 'Sinkronisasi gagal. Data tetap aman di antrean offline.');
      lastSyncError.value = message;

      // No HTTP response means the network itself is down, even if the
      // browser reports navigator.onLine optimistically after a reload.
      if (status === null) {
        isOnline.value = false;
        scheduleRetry();
      }

      if (status === 409 && code === 'outlet_inactive') {
        overrideState.value = { code: 'outlet_inactive', message };
      } else if (status === 403 && code === 'device_deactivated') {
        overrideState.value = { code: 'device_deactivated', message };
      }

      await markAttemptFailed(batch, message);

      return { synced: 0, error: message };
    } finally {
      isSyncing.value = false;
    }
  };

  const syncOutbox = async (options: { adminOverride?: boolean; overrideReason?: string } = {}): Promise<{
    synced: number;
    skipped?: boolean;
    results?: OfflineSyncOrderResult[];
    error?: string;
  }> => {
    if (syncableOrders.value.length === 0) return { synced: 0 };
    if (isSyncing.value) return { synced: 0, skipped: true };

    const runWithLocks = async (): Promise<{
      synced: number;
      skipped?: boolean;
      results?: OfflineSyncOrderResult[];
      error?: string;
    }> => {
      if (!isOnline.value) return { synced: 0, skipped: true };

      const owner = newIdempotencyKey();
      const acquiredLease = await acquireFallbackLease(owner, FALLBACK_LEASE_TTL_MS);

      if (!acquiredLease) return { synced: 0, skipped: true };

      try {
        return await performSync(options);
      } finally {
        await releaseFallbackLease(owner);
      }
    };

    const locks = typeof navigator !== 'undefined'
      ? (navigator.locks as LockManager | undefined)
      : undefined;

    if (locks !== undefined && typeof locks.request === 'function') {
      let result: Awaited<ReturnType<typeof performSync>> | null = null;
      await locks.request('selarasa-offline-sync', { ifAvailable: true }, async (lock) => {
        if (lock === null) return;
        result = await runWithLocks();
      });

      return result ?? { synced: 0, skipped: true };
    }

    if (fallbackLockHeld) return { synced: 0, skipped: true };
    fallbackLockHeld = true;

    try {
      return await runWithLocks();
    } finally {
      fallbackLockHeld = false;
    }
  };

  const syncWithAdminOverride = async (reason: string): Promise<{ synced: number; error?: string }> => {
    const trimmed = reason.trim();
    if (trimmed.length < 5) {
      lastSyncError.value = 'Alasan override wajib diisi minimal 5 karakter.';
      return { synced: 0, error: lastSyncError.value };
    }

    return syncOutbox({ adminOverride: true, overrideReason: trimmed });
  };

  const openGuard = (action: string): void => {
    guardState.value = { action, pendingCount: outbox.value.length };
  };

  const closeGuard = (): void => {
    guardState.value = null;
  };

  const syncNowFromGuard = async (): Promise<void> => {
    await syncOutbox();
    if (outbox.value.length === 0) {
      closeGuard();
    } else if (guardState.value !== null) {
      guardState.value = { ...guardState.value, pendingCount: outbox.value.length };
    }
  };

  const resetLocalApp = async (): Promise<boolean> => {
    if (hasUnsyncedOutbox.value) {
      openGuard('Reset Aplikasi');
      return false;
    }

    await clearOfflineDatabase();
    device.value = null;
    bootstrap.value = null;
    catalogCache.value = null;
    sessionMeta.value = null;
    outbox.value = [];
    lastSyncAt.value = null;
    lastSyncError.value = null;
    overrideState.value = null;

    return true;
  };

  const handleOnlineEvent = (): void => {
    clearRetryTimer();
    isOnline.value = true;
    void syncOutbox();
  };

  const handleOfflineEvent = (): void => {
    isOnline.value = false;
    if (syncableOrders.value.length > 0) {
      scheduleRetry();
    }
  };

  const initialize = async (): Promise<void> => {
    await refreshFromStorage();
    isOnline.value = typeof navigator === 'undefined' ? true : navigator.onLine !== false;

    if (!listenersAttached && typeof window !== 'undefined') {
      window.addEventListener('online', handleOnlineEvent);
      window.addEventListener('offline', handleOfflineEvent);
      listenersAttached = true;
    }

    if (heartbeatTimer === null && typeof window !== 'undefined') {
      heartbeatTimer = window.setInterval(() => {
        if (isOnline.value && syncableOrders.value.length > 0) {
          void syncOutbox();
        }
      }, HEARTBEAT_INTERVAL_MS);
    }

    isInitialized.value = true;

    if (syncableOrders.value.length > 0) {
      if (isOnline.value) {
        void syncOutbox();
      } else {
        scheduleRetry();
      }
    }
  };

  const ensureInitialized = async (): Promise<void> => {
    if (!isInitialized.value) await initialize();
  };

  return {
    device,
    bootstrap,
    catalogCache,
    sessionMeta,
    outbox,
    isOnline,
    isOffline,
    isInitialized,
    isSyncing,
    isBootstrapping,
    lastSyncAt,
    lastSyncError,
    lastBootstrapError,
    lastSyncedResults,
    overrideState,
    guardState,
    panelOpen,
    storagePersisted,
    pendingCount,
    syncableOrders,
    syncableCount,
    hasUnsyncedOutbox,
    clockOffsetMs,
    catalogVersion,
    isSessionValid,
    statusKey,
    initialize,
    ensureInitialized,
    refreshFromStorage,
    setOnline,
    rememberActiveChannel,
    registerAndBootstrap,
    rememberShift,
    buildQuote,
    enqueueOrder,
    syncOutbox,
    syncWithAdminOverride,
    openGuard,
    closeGuard,
    syncNowFromGuard,
    resetLocalApp,
  };
});
