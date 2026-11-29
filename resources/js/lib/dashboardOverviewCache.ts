import type { Batch, Layout } from '@/lib/dashboardOverview';

const schema = 2;
const profiles = 'profiles';
const metadata = 'metadata';
const database = 'prospera-dashboard';
const timeout = 400;
let connection: Promise<IDBDatabase> | undefined;
let disabled = false;
let localEpoch = 0;

export type CacheScope = {
    userId: number;
    profileId: number;
    currencyRevision: number;
    timezone: string;
    today: string;
};

type Snapshot = {
    userId: number;
    profileId: number;
    key: string;
    batch: Batch;
};
type CacheRead = { local: number; durable: number; batch?: Batch };

const fingerprint = (scope: CacheScope, layout: Layout) =>
    JSON.stringify([
        schema,
        scope.userId,
        scope.profileId,
        scope.currencyRevision,
        layout.layout_id,
        layout.revision,
        layout.period,
        scope.timezone,
        scope.today,
    ]);

function open(): Promise<IDBDatabase> {
    connection ??= new Promise((resolve, reject) => {
        const request = indexedDB.open(database, schema);
        let failed = false;
        const fail = () => {
            failed = true;
            clearTimeout(deadline);
            reject(new Error('IndexedDB unavailable'));
        };
        const deadline = setTimeout(fail, timeout);
        request.onblocked = request.onerror = fail;
        request.onupgradeneeded = () => {
            if (failed) {
                request.transaction?.abort();
                return;
            }
            const db = request.result;
            if (db.objectStoreNames.contains(profiles))
                db.deleteObjectStore(profiles);
            db.createObjectStore(profiles, {
                keyPath: ['userId', 'profileId'],
            }).createIndex('user', 'userId');
            if (db.objectStoreNames.contains(metadata))
                db.deleteObjectStore(metadata);
            db.createObjectStore(metadata);
        };
        request.onsuccess = () => {
            clearTimeout(deadline);
            const db = request.result;
            if (failed) {
                db.close();
                return;
            }
            db.onversionchange = () => {
                db.close();
                disabled = true;
            };
            resolve(db);
        };
    });
    return connection;
}

async function transact<T>(
    mode: IDBTransactionMode,
    run: (tx: IDBTransaction, set: (value: T) => void) => void,
    purge = false,
): Promise<T | undefined> {
    if ((disabled && !purge) || typeof indexedDB === 'undefined') return;
    try {
        const db = await open();
        if (disabled && !purge) return;
        return await new Promise<T | undefined>((resolve, reject) => {
            const tx = db.transaction([metadata, profiles], mode);
            let result: T | undefined;
            const deadline = setTimeout(() => {
                reject(new Error('IndexedDB transaction timed out'));
                try {
                    tx.abort();
                } catch {
                    /* Already settled. */
                }
            }, timeout);
            tx.onabort = tx.onerror = () => {
                clearTimeout(deadline);
                reject(tx.error);
            };
            tx.oncomplete = () => {
                clearTimeout(deadline);
                resolve(result);
            };
            run(tx, (value) => {
                result = value;
            });
        });
    } catch {
        disabled = true;
        return undefined;
    }
}

export function cacheReadIsCurrent(read: CacheRead) {
    return !disabled && read.local === localEpoch;
}

/** Capture a durable write fence and (only for a fresh unredacted layout) a matching snapshot. */
export async function beginOverviewCache(
    scope: CacheScope,
    layout: Layout,
    allowSnapshot: boolean,
): Promise<CacheRead | undefined> {
    const local = localEpoch;
    const key = fingerprint(scope, layout);
    const read = await transact<CacheRead>('readonly', (tx, set) => {
        const epoch = tx.objectStore(metadata).get('epoch');
        epoch.onsuccess = () => {
            const durable = Number(epoch.result ?? 0);
            if (!allowSnapshot) {
                set({ local, durable });
                return;
            }
            const snapshot: IDBRequest<Snapshot | undefined> = tx
                .objectStore(profiles)
                .get([scope.userId, scope.profileId]);
            snapshot.onsuccess = () =>
                set({
                    local,
                    durable,
                    batch:
                        snapshot.result?.key === key
                            ? snapshot.result.batch
                            : undefined,
                });
        };
    });
    return read && cacheReadIsCurrent(read) ? read : undefined;
}

function fencedWrite(read: CacheRead, mutate: (table: IDBObjectStore) => void) {
    if (!cacheReadIsCurrent(read)) return;
    return transact<boolean>('readwrite', (tx, set) => {
        const epoch = tx.objectStore(metadata).get('epoch');
        epoch.onsuccess = () => {
            if (
                !cacheReadIsCurrent(read) ||
                Number(epoch.result ?? 0) !== read.durable
            )
                return;
            mutate(tx.objectStore(profiles));
            set(true);
        };
    });
}

export async function writeOverviewCache(
    scope: CacheScope,
    layout: Layout,
    batch: Batch,
    read: CacheRead | undefined,
) {
    if (
        Object.values(batch.widgets).some(
            (widget) => widget.status === 'restricted',
        )
    ) {
        // Drop the entire previous snapshot and fence other tabs' old
        // responses. Never write a batch that reported any restriction.
        await purgeOverviewCache(scope.userId, scope.profileId);
        return;
    }
    if (
        !read ||
        batch.layout_id !== layout.layout_id ||
        batch.to !== scope.today ||
        batch.revision !== layout.revision ||
        batch.period !== layout.period
    )
        return;
    // Delete first so a failing put (e.g. quota) cannot retain the older data.
    if (
        await fencedWrite(read, (table) => {
            table.delete([scope.userId, scope.profileId]);
        })
    ) {
        await fencedWrite(read, (table) => {
            try {
                table.put({
                    userId: scope.userId,
                    profileId: scope.profileId,
                    key: fingerprint(scope, layout),
                    batch,
                } satisfies Snapshot);
            } catch {
                // Synchronous provider failures also disable future reads.
                table.transaction.abort();
            }
        });
    }
}

export function purgeOverviewCache(userId?: number, profileId?: number) {
    localEpoch++;
    // IndexedDB serializes this with writers from ALL tabs. The epoch bump
    // and eviction are one transaction; a pre-purge batch cannot reinsert.
    return transact(
        'readwrite',
        (tx) => {
            const meta = tx.objectStore(metadata);
            const epoch = meta.get('epoch');
            epoch.onsuccess = () => {
                meta.put(Number(epoch.result ?? 0) + 1, 'epoch');
            };
            const table = tx.objectStore(profiles);
            if (userId === undefined) {
                table.clear();
            } else if (profileId !== undefined) {
                table.delete([userId, profileId]);
            } else {
                const cursor = table
                    .index('user')
                    .openKeyCursor(IDBKeyRange.only(userId));
                cursor.onsuccess = () => {
                    const entry = cursor.result;
                    if (!entry) return;
                    table.delete(entry.primaryKey);
                    entry.continue();
                };
            }
        },
        true,
    );
}
