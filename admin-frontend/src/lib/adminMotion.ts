export const appearanceApplied = 'xb:admin-appearance-applied';

export interface Presets {
  interactions: string;
}

const presets = {
  menu: 'slide', sidebar: 'smooth', page: 'fade', card: 'rise', 'card-hover': 'lift',
  button: 'press', dialog: 'fade', dropdown: 'fade', 'table-row': 'highlight',
};

export const noMotion: Presets = { interactions: '' };

// Only panel-defined values cross from computed style into the runtime.
export function readPresets(get: (property: string) => string): Presets {
  const read = (name: string) => get(`--xb-fx-${name}`).trim();
  if (read('version') !== '1') return noMotion;
  const items: string[] = [];
  for (const [key, value] of Object.entries(presets)) {
    const selected = read(key);
    if (selected && selected !== value) return noMotion;
    if (selected) items.push(key);
  }
  return { interactions: items.join(' ') };
}

export function preferenceKey(base: string, id: unknown): string | null {
  if (typeof id !== 'string' || !/^[1-9]\d*$/.test(id)) return null;
  try {
    const path = new URL(base, 'https://panel.invalid/').pathname.replace(/\/+$/, '') + '/';
    return `xboard_admin_motion:v1:${encodeURIComponent(path)}:${id}`;
  } catch {
    return null;
  }
}

interface Permission {
  pending: boolean;
  visible: boolean;
  enabled: boolean;
  blocked: boolean;
  reduced: boolean;
  stopped: boolean;
  solid?: boolean;
}

export function playback(presets: Presets, state: Permission) {
  const { pending, visible, enabled, blocked, reduced, stopped } = state;
  const allowed = !pending && visible && enabled && !blocked && !reduced && !stopped;
  return {
    permission: pending ? 'pending' : allowed ? 'on' : 'off',
    custom: allowed && !state.solid,
    session: allowed ? presets : null,
    interactions: allowed ? presets.interactions : '',
  };
}

export interface MotionChoice {
  key: string;
  enabled: boolean;
  temporary: boolean;
}

export function readChoice(key: string): MotionChoice {
  try {
    const value = localStorage.getItem(key);
    return { key, enabled: value === null || value === '1', temporary: false };
  } catch {
    return { key, enabled: false, temporary: true };
  }
}

export function saveChoice(key: string, enabled: boolean): MotionChoice {
  try {
    localStorage.setItem(key, enabled ? '1' : '0');
    return { key, enabled, temporary: false };
  } catch {
    return { key, enabled, temporary: true };
  }
}
