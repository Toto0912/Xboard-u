/** API responses can contain legacy digit strings as well as numeric IDs. */
export function positiveId(value: unknown): number | null {
  const id = typeof value === 'string' && /^\s*\d+\s*$/.test(value) ? Number(value) : value;
  return typeof id === 'number' && Number.isSafeInteger(id) && id > 0 ? id : null;
}

export function changesBinding(from: unknown, to: unknown): boolean {
  const source = positiveId(from);
  return source !== null && source !== positiveId(to);
}

export function bindingChangeCount(
  page: ReadonlyArray<{ id: number; machine_id?: number | string | null }>,
  selectedIds: readonly number[],
  target: number | null,
): number {
  const selected = new Set(selectedIds);
  return page.filter((node) => selected.has(node.id) && changesBinding(node.machine_id, target)).length;
}

export type NodeBindings = Record<number, number | null>;
export interface BindingGuard {
  original_bindings: NodeBindings;
  original_enabled: Record<number, boolean>;
  original_revision?: string;
  migration_id?: string;
}

type BindingRow = { id: number; machine_id?: number | string | null; enabled: boolean };

export function bindingSnapshot(nodes: readonly BindingRow[], revision?: string): BindingGuard {
  return {
    original_bindings: Object.fromEntries(nodes.map((node) => [node.id, positiveId(node.machine_id)])),
    original_enabled: Object.fromEntries(nodes.map((node) => [node.id, node.enabled])),
    ...(revision && { original_revision: revision }),
  };
}

// A missing heartbeat is not a disabled machine. Keep existing bindings and
// let administrators stage disabled nodes, or move away from a disabled source.
export function blocksBinding(
  target: { id: number; is_active: boolean } | null | undefined,
  nodes: readonly BindingRow[],
): boolean {
  return target?.is_active === false && nodes.some(
    (node) => node.enabled && positiveId(node.machine_id) !== target.id,
  );
}

// Compare editor values before protocol defaults and hidden fields are serialized.
export function bindingOnlyEdit<T extends Record<string, unknown>>(
  source: number | null,
  target: number | null,
  initial: T,
  current: NoInfer<T>,
): boolean {
  return source !== target && Object.keys(initial).every(
    (key) => JSON.stringify(initial[key]) === JSON.stringify(current[key]),
  );
}

export interface MigrationProgress {
  request_id: string;
  state: 'waiting' | 'confirmed' | 'unconfirmed';
  unconfirmed: number[];
}

const WAIT_MS = 3000;

// A single deadline includes dispatch and every poll for the entire batch.
// Only the original click can submit. A late result has no write callback.
export async function waitForMigration(
  affected: number[],
  signal: AbortSignal,
  request: (id: string | undefined, signal: AbortSignal) => Promise<MigrationProgress>,
): Promise<{ id?: string; missing: number[] }> {
  signal.throwIfAborted();
  const stop = new AbortController();
  const cancel = () => stop.abort();
  const deadline = performance.now() + WAIT_MS;
  const timer = setTimeout(cancel, WAIT_MS);
  signal.addEventListener('abort', cancel, { once: true });
  let missing = affected;
  let id: string | undefined;
  try {
    while (!stop.signal.aborted && performance.now() < deadline) {
      const data = await request(id, stop.signal);
      if (stop.signal.aborted || performance.now() >= deadline) break;
      if (typeof data?.request_id !== 'string' || !/^[a-f0-9]{32}$/.test(data.request_id) ||
          (id && data.request_id !== id) || !Array.isArray(data.unconfirmed) ||
          !data.unconfirmed.every((node) => affected.includes(node)) ||
          new Set(data.unconfirmed).size !== data.unconfirmed.length) break;
      id = data.request_id;
      if (data.state === 'confirmed' && data.unconfirmed.length === 0) return { id, missing: [] };
      if (!data.unconfirmed.length || !['waiting', 'unconfirmed'].includes(data.state)) break;
      missing = data.unconfirmed;
      if (data.state !== 'waiting') break;
      await new Promise<void>((resolve) => {
        const next = setTimeout(wake, 120);
        function wake() {
          clearTimeout(next);
          stop.signal.removeEventListener('abort', wake);
          resolve();
        }
        stop.signal.addEventListener('abort', wake, { once: true });
      });
    }
  } catch (error) {
    if (!stop.signal.aborted) throw error;
  } finally {
    clearTimeout(timer);
    signal.removeEventListener('abort', cancel);
  }
  signal.throwIfAborted();
  return { missing };
}
