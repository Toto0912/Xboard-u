import type { ThemeConfigField, ThemesPayload } from '@/api/theme';
import type { ThemeUpdate } from '@/lib/appearance';

export function matchesUserTheme(list: ThemesPayload, review: ThemeUpdate) {
  const target = list.themes[review.id];
  return target?.name === review.id && !target.is_system
    && String(target.version ?? '0.0.0').trim() === review.from
    && (list.active === review.id) === review.active;
}

type Values = Record<string, unknown>;
type ReadConfig = (name: string, signal: AbortSignal) => Promise<Values>;
type WriteConfig = (name: string, values: Values) => Promise<unknown>;

// A save outlives its dialog. Reopening that theme must read after the write settles.
const saves = new Map<string, Promise<unknown>>();

export function hasUserThemeSave() {
  return saves.size > 0;
}

export function createThemeConfigEditor(read: ReadConfig, write: WriteConfig) {
  let controller: AbortController | undefined;

  function close() {
    controller?.abort();
    controller = undefined;
  }

  function open(name: string, fields: ThemeConfigField[]) {
    close();
    controller = new AbortController();
    const { signal } = controller;
    let ready = false;

    async function load() {
      const pending = saves.get(name);
      if (pending) await pending.catch(() => undefined);
      signal.throwIfAborted();
      const values = await read(name, signal);
      signal.throwIfAborted();
      const result = Object.fromEntries(fields.map(({ field_name: key, default_value }) => [
        key, values[key] === undefined ? default_value ?? '' : values[key],
      ]));
      ready = true;
      return result;
    }

    function save(values: Values) {
      if (!ready || signal.aborted || saves.has(name)) return;
      const snapshot = Object.fromEntries(fields.map(({ field_name: key }) => [key, values[key]]));
      const pending = write(name, snapshot).finally(() => saves.delete(name));
      saves.set(name, pending);
      return pending;
    }

    // A settled write can close only its own dialog, even after another tab signs out.
    function saveTarget(sameSession: boolean) {
      if (!sameSession) return signal.aborted ? 'ignore' : 'close';
      return signal.aborted ? 'background' : 'dialog';
    }

    return { name, signal, load, save, saveTarget };
  }

  return { open, close };
}
