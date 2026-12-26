import type {
  OfflineCatalogCache,
  OfflineDeviceMeta,
  OfflineOutboxOrder,
  OfflineSessionMeta,
  OfflineSyncLease,
} from '../types';

/**
 * Minimal IndexedDB layer for the offline outbox.
 *
 * Stores are versioned (v1): device_meta, catalog_cache, offline_session_meta,
 * outbox_orders. Only zero-secret operational data is stored here.
 *
 * jsdom/Vitest runs without indexedDB by default; an in-memory fallback keeps
 * unit tests and environments with blocked storage functional.
 */

const DB_NAME = 'selarasa-pos-offline';
const DB_VERSION = 1;

export const OFFLINE_STORES = {
  device: 'device_meta',
  catalog: 'catalog_cache',
  session: 'offline_session_meta',
  outbox: 'outbox_orders',
} as const;

type StoreName = (typeof OFFLINE_STORES)[keyof typeof OFFLINE_STORES];

const memory = new Map<string, Map<string, unknown>>();
const memoryInit = () => {
  if (memory.size === 0) {
    for (const name of Object.values(OFFLINE_STORES)) {
      memory.set(name, new Map());
    }
  }
};

let dbPromise: Promise<IDBDatabase> | null = null;
let useMemoryFallback = false;

const indexedDbFactory = (): IDBFactory | null => {
  try {
    return typeof globalThis.indexedDB !== 'undefined' ? globalThis.indexedDB : null;
  } catch {
    return null;
  }
};

const memoryEnabled = (): boolean => useMemoryFallback || indexedDbFactory() === null;

const openDatabase = (): Promise<IDBDatabase> => {
  if (dbPromise !== null) return dbPromise;

  const factory = indexedDbFactory();
  if (factory === null) {
    useMemoryFallback = true;
    return Promise.reject(new Error('indexedDB unavailable'));
  }

  dbPromise = new Promise<IDBDatabase>((resolve, reject) => {
    const request = factory.open(DB_NAME, DB_VERSION);

    request.onupgradeneeded = () => {
      const db = request.result;

      if (!db.objectStoreNames.contains(OFFLINE_STORES.device)) {
        db.createObjectStore(OFFLINE_STORES.device, { keyPath: 'key' });
      }
      if (!db.objectStoreNames.contains(OFFLINE_STORES.catalog)) {
        db.createObjectStore(OFFLINE_STORES.catalog, { keyPath: 'key' });
      }
      if (!db.objectStoreNames.contains(OFFLINE_STORES.session)) {
        db.createObjectStore(OFFLINE_STORES.session, { keyPath: 'key' });
      }
      if (!db.objectStoreNames.contains(OFFLINE_STORES.outbox)) {
        const outbox = db.createObjectStore(OFFLINE_STORES.outbox, { keyPath: 'client_order_uuid' });
        outbox.createIndex('status', 'status', { unique: false });
        outbox.createIndex('local_seq', 'local_seq', { unique: false });
      }
    };

    request.onsuccess = () => resolve(request.result);
    request.onerror = () => {
      dbPromise = null;
      useMemoryFallback = true;
      reject(request.error ?? new Error('Unable to open offline database'));
    };
  });

  return dbPromise;
};

const keyOf = (store: StoreName, value: unknown): string => {
  if (typeof value === 'object' && value !== null) {
    if (store === OFFLINE_STORES.outbox) {
      return String((value as { client_order_uuid?: unknown }).client_order_uuid ?? '');
    }
    return String((value as { key?: unknown }).key ?? '');
  }
  return String(value);
};

const memoryStore = (store: StoreName): Map<string, unknown> => {
  memoryInit();
  return memory.get(store) as Map<string, unknown>;
};

export async function dbGet<T>(store: StoreName, key: string): Promise<T | undefined> {
  if (memoryEnabled()) {
    return memoryStore(store).get(key) as T | undefined;
  }

  try {
    const db = await openDatabase();
    return await new Promise<T | undefined>((resolve, reject) => {
      const request = db.transaction(store, 'readonly').objectStore(store).get(key);
      request.onsuccess = () => resolve(request.result as T | undefined);
      request.onerror = () => reject(request.error);
    });
  } catch {
    useMemoryFallback = true;
    return memoryStore(store).get(key) as T | undefined;
  }
}

export async function dbPut<T>(store: StoreName, value: T): Promise<void> {
  // Vue refs expose reactive proxies; structured clone rejects Proxies.
  const plainValue = JSON.parse(JSON.stringify(value)) as T;

  if (memoryEnabled()) {
    memoryStore(store).set(keyOf(store, plainValue), plainValue);
    return;
  }

  try {
    const db = await openDatabase();
    await new Promise<void>((resolve, reject) => {
      const tx = db.transaction(store, 'readwrite');
      tx.objectStore(store).put(plainValue);
      tx.oncomplete = () => resolve();
      tx.onerror = () => reject(tx.error);
      tx.onabort = () => reject(tx.error);
    });
  } catch {
    useMemoryFallback = true;
    memoryStore(store).set(keyOf(store, plainValue), plainValue);
  }
}

export async function dbDelete(store: StoreName, key: string): Promise<void> {
  if (memoryEnabled()) {
    memoryStore(store).delete(key);
    return;
  }

  try {
    const db = await openDatabase();
    await new Promise<void>((resolve, reject) => {
      const tx = db.transaction(store, 'readwrite');
      tx.objectStore(store).delete(key);
      tx.oncomplete = () => resolve();
      tx.onerror = () => reject(tx.error);
    });
  } catch {
    useMemoryFallback = true;
    memoryStore(store).delete(key);
  }
}

export async function dbGetAll<T>(store: StoreName): Promise<T[]> {
  if (memoryEnabled()) {
    return Array.from(memoryStore(store).values()) as T[];
  }

  try {
    const db = await openDatabase();
    return await new Promise<T[]>((resolve, reject) => {
      const request = db.transaction(store, 'readonly').objectStore(store).getAll();
      request.onsuccess = () => resolve((request.result ?? []) as T[]);
      request.onerror = () => reject(request.error);
    });
  } catch {
    useMemoryFallback = true;
    return Array.from(memoryStore(store).values()) as T[];
  }
}

export async function readDeviceMeta(): Promise<OfflineDeviceMeta | undefined> {
  return dbGet<OfflineDeviceMeta>(OFFLINE_STORES.device, 'device');
}

export async function writeDeviceMeta(meta: OfflineDeviceMeta): Promise<void> {
  await dbPut(OFFLINE_STORES.device, meta);
}

export async function readCatalogCache(): Promise<OfflineCatalogCache | undefined> {
  return dbGet<OfflineCatalogCache>(OFFLINE_STORES.catalog, 'catalog');
}

export async function writeCatalogCache(cache: OfflineCatalogCache): Promise<void> {
  await dbPut(OFFLINE_STORES.catalog, cache);
}

export async function readSessionMeta(): Promise<OfflineSessionMeta | undefined> {
  return dbGet<OfflineSessionMeta>(OFFLINE_STORES.session, 'session');
}

export async function writeSessionMeta(session: OfflineSessionMeta): Promise<void> {
  await dbPut(OFFLINE_STORES.session, session);
}

export async function readOutboxOrders(): Promise<OfflineOutboxOrder[]> {
  const orders = await dbGetAll<OfflineOutboxOrder>(OFFLINE_STORES.outbox);
  return orders.sort((a, b) => a.local_seq - b.local_seq);
}

export async function putOutboxOrder(order: OfflineOutboxOrder): Promise<void> {
  await dbPut(OFFLINE_STORES.outbox, order);
}

export async function removeOutboxOrder(clientOrderUuid: string): Promise<void> {
  await dbDelete(OFFLINE_STORES.outbox, clientOrderUuid);
}

/**
 * Atomically increment the device-local sequence in one readwrite
 * transaction. Throws when no device has been registered.
 */
export async function nextLocalSequence(): Promise<{ device: OfflineDeviceMeta; sequence: number }> {
  if (memoryEnabled()) {
    const store = memoryStore(OFFLINE_STORES.device);
    const current = store.get('device') as OfflineDeviceMeta | undefined;
    if (current === undefined) throw new Error('Offline device is not registered.');
    const sequence = (current.local_seq ?? 0) + 1;
    const updated: OfflineDeviceMeta = { ...current, local_seq: sequence };
    store.set('device', updated);
    return { device: updated, sequence };
  }

  try {
    const db = await openDatabase();
    return await new Promise<{ device: OfflineDeviceMeta; sequence: number }>((resolve, reject) => {
      const tx = db.transaction(OFFLINE_STORES.device, 'readwrite');
      const store = tx.objectStore(OFFLINE_STORES.device);
      const request = store.get('device');
      let result: { device: OfflineDeviceMeta; sequence: number } | null = null;

      request.onsuccess = () => {
        const current = request.result as OfflineDeviceMeta | undefined;
        if (current === undefined) {
          return;
        }
        const sequence = (current.local_seq ?? 0) + 1;
        const updated: OfflineDeviceMeta = { ...current, local_seq: sequence };
        store.put(updated);
        result = { device: updated, sequence };
      };
      tx.oncomplete = () => {
        if (result === null) {
          reject(new Error('Offline device is not registered.'));
          return;
        }
        resolve(result);
      };
      tx.onerror = () => reject(tx.error);
      tx.onabort = () => reject(tx.error);
    });
  } catch {
    useMemoryFallback = true;
    return nextLocalSequence();
  }
}

/**
 * Fallback single-tab lease for browsers without Web Locks.
 * Returns true when the caller acquired the lease.
 */
export async function acquireFallbackLease(owner: string, ttlMs: number): Promise<boolean> {
  const now = Date.now();
  const existing = await dbGet<OfflineSyncLease>(OFFLINE_STORES.device, 'sync_lease');

  if (existing !== undefined && existing.expires_at > now && existing.owner !== owner) {
    return false;
  }

  const lease: OfflineSyncLease = { key: 'sync_lease', owner, expires_at: now + ttlMs };
  await dbPut(OFFLINE_STORES.device, lease);
  return true;
}

export async function releaseFallbackLease(owner: string): Promise<void> {
  const existing = await dbGet<OfflineSyncLease>(OFFLINE_STORES.device, 'sync_lease');
  if (existing !== undefined && existing.owner === owner) {
    await dbDelete(OFFLINE_STORES.device, 'sync_lease');
  }
}

export async function readValidOfflineSession(nowMs: number = Date.now()): Promise<OfflineSessionMeta | null> {
  const session = await readSessionMeta();
  if (session === undefined) return null;
  if (Date.parse(session.expires_at) <= nowMs) return null;
  return session;
}

/** Test helper: clear stores without deleting the database. */
export async function clearOfflineDatabase(): Promise<void> {
  if (memoryEnabled()) {
    memoryInit();
    for (const store of memory.values()) store.clear();
    return;
  }

  try {
    const db = await openDatabase();
    await new Promise<void>((resolve, reject) => {
      const tx = db.transaction(Object.values(OFFLINE_STORES), 'readwrite');
      for (const store of Object.values(OFFLINE_STORES)) {
        tx.objectStore(store).clear();
      }
      tx.oncomplete = () => resolve();
      tx.onerror = () => reject(tx.error);
    });
  } catch {
    useMemoryFallback = true;
    memoryInit();
    for (const store of memory.values()) store.clear();
  }
}

/** Test helper: drop the cached connection and delete the database. */
export async function resetOfflineDatabaseForTests(): Promise<void> {
  if (dbPromise !== null) {
    try {
      const db = await dbPromise;
      db.close();
    } catch {
      // ignore
    }
    dbPromise = null;
  }

  const factory = indexedDbFactory();

  if (factory !== null && !memoryEnabled()) {
    await new Promise<void>((resolve) => {
      const request = factory.deleteDatabase(DB_NAME);
      request.onsuccess = () => resolve();
      request.onerror = () => resolve();
      request.onblocked = () => resolve();
    });
  }

  memoryInit();
  for (const store of memory.values()) store.clear();
  useMemoryFallback = false;
}
