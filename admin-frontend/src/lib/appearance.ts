import type { QueryClient } from '@tanstack/react-query';

export const appearancesKey = ['admin-appearances'] as const;
export const appearanceWriteKey = [...appearancesKey, 'write'] as const;

export type Extension = 'none' | 'css' | 'js' | 'both';

export function hasScript(value: Extension) {
  return value === 'js' || value === 'both';
}

export function hasMotionCss(value: Extension) {
  return value === 'css' || value === 'both';
}

function validExtension(value: unknown): value is Extension {
  return value === 'none' || value === 'css' || value === 'js' || value === 'both';
}

export interface AppearanceDescriptor {
  id: string;
  revision: string | null;
  extension: Extension;
}

export interface ThemeUpdate {
  id: string;
  name: string;
  from: string;
  to: string;
  active: boolean;
  revision: string | null;
  confirmation: string;
  reset_fields?: string[];
  expected?: string;
  from_extension?: Extension;
  to_extension?: Extension;
}

export interface ThemeUpload {
  file: File;
  review?: ThemeUpdate;
}

export const appearanceColors = ['default', 'green', 'blue', 'purple', 'orange', 'darkblue'] as const;

export interface AppearanceSettings {
  theme_color: (typeof appearanceColors)[number];
  background_url: string;
}

export function validBackground(url: string) {
  if (!url) return true;
  if (!/^https:\/\/[^/\\?#]/i.test(url) || /[\s\x00-\x1f\x7f<>"\\]/.test(url)
    || new TextEncoder().encode(url).length > 2048) return false;
  try {
    const parsed = new URL(url);
    return !parsed.username && !parsed.password && !url.split('/')[2].includes('@');
  } catch {
    return false;
  }
}

type Choice = string | boolean;

export interface EditableAppearance extends AppearanceSettings {
  custom?: Record<string, Choice>;
}

export interface RuntimeAppearance extends AppearanceSettings {
  script?: Record<string, Choice>;
}

type BoundField = { field_name: string; label: string; bind: string; group?: string } & (
  | { field_type: 'switch'; default_value: boolean }
  | { field_type: 'select'; default_value: string; select_options: Record<string, string>; enabled_by?: string }
);

type Field = { field_name: 'theme_color'; select_options?: Record<string, string> }
  | { field_name: 'background_url' }
  | BoundField;

const systemFields: Field[] = [{ field_name: 'theme_color' }, { field_name: 'background_url' }];
const separateGlass = ['sidebar.opacity', 'sidebar.blur', 'card.opacity', 'card.blur'];
const sharedGlass = ['glass.opacity', 'glass.blur'];
const bindings = new Set([
  'sidebar.width', 'sidebar.margin', 'menu.radius', 'menu.padding', 'card.radius',
  ...separateGlass, ...sharedGlass,
]);
const maxFields = 32;
const maxOptions = 16;
const reserved = new Set(['id', 'expected', 'revision', 'active', 'configs', 'settings',
  'custom', 'constructor', 'prototype', '__proto__', 'custom_html']);

function fieldName(key: unknown): key is string {
  return typeof key === 'string' && /^[a-z][a-z0-9_]{0,31}$/.test(key) && !reserved.has(key);
}

function label(value: unknown, max: number): value is string {
  return typeof value === 'string' && !!value.trim() && [...value].length <= max && !/[<>\p{Cc}]/u.test(value);
}

function options(raw: unknown, bind?: string): Record<string, string> {
  check(record(raw));
  const entries = Object.entries(raw);
  const colors = bind === undefined;
  check(entries.length >= 2 && entries.length <= maxOptions);
  const result: Record<string, string> = {};
  const seen = new Set<string>();
  for (const [key, text] of entries) {
    // Only check the wire format and membership here. CSS ranges and transforms live on the server.
    if (colors) check(appearanceColors.some((color) => color === key));
    else if (bind.startsWith('script.')) {
      check(/^(?:[A-Za-z][A-Za-z0-9_.-]{0,31}|\d{1,8}\.\d{1,6})$/.test(key)
        && key !== 'constructor' && key !== 'prototype');
    } else check(/^(?:inherit|none|\d+px|\d\.\d{2})$/.test(key));
    check(label(text, 32) && !seen.has(text.trim()));
    seen.add(text.trim());
    result[key] = text;
  }
  if (colors) check(Object.hasOwn(result, 'default'));
  return result;
}

function readFields(raw: unknown, allowScript: boolean): Field[] {
  check(Array.isArray(raw) && raw.length > 0 && raw.length <= maxFields);
  const names = new Set<string>();
  const used = new Set<string>();
  const switches = new Set<string>();
  const fields = raw.map((item: unknown): Field => {
    check(record(item));
    const { field_name: name, bind, default_value: value } = item;
    check(fieldName(name) && !names.has(name));
    names.add(name);
    const count = Object.keys(item).length;
    if (name === 'background_url') {
      check(count === 1);
      return { field_name: name };
    }
    if (name === 'theme_color') {
      if (count === 1) return { field_name: name };
      check(count === 2);
      return { field_name: name, select_options: options(item.select_options) };
    }
    check(typeof bind === 'string' && !used.has(bind) && label(item.label, 40));
    const script = bind.startsWith('script.');
    check(script ? allowScript && fieldName(bind.slice(7)) : bindings.has(bind));
    used.add(bind);
    const base: Pick<BoundField, 'field_name' | 'label' | 'bind' | 'group'> = {
      field_name: name, label: item.label, bind,
    };
    if ('group' in item) {
      check(script && label(item.group, 40));
      base.group = item.group;
    }
    const extra = Object.keys(base).length;
    if (item.field_type === 'switch') {
      check(script && count === extra + 2 && typeof value === 'boolean');
      switches.add(name);
      return { ...base, field_type: 'switch', default_value: value };
    }
    check(item.field_type === 'select' && count === extra + 3 + Number('enabled_by' in item));
    const choices = options(item.select_options, bind);
    check(typeof value === 'string' && Object.hasOwn(choices, value));
    const field: BoundField = { ...base, field_type: 'select', default_value: value, select_options: choices };
    if ('enabled_by' in item) {
      check(script && typeof item.enabled_by === 'string' && switches.has(item.enabled_by));
      field.enabled_by = item.enabled_by;
    }
    return field;
  });
  check(!sharedGlass.some(key => used.has(key)) || !separateGlass.some(key => used.has(key)));
  return fields;
}

function readChoice(field: BoundField, value: unknown): Choice {
  if (field.field_type === 'switch') check(typeof value === 'boolean');
  else check(typeof value === 'string' && Object.hasOwn(field.select_options, value));
  return value;
}

function readSettings(raw: unknown, configs?: Field[]): EditableAppearance {
  check(record(raw) && typeof raw.theme_color === 'string' && typeof raw.background_url === 'string');
  const color = appearanceColors.find((name) => name === raw.theme_color);
  check(color && validBackground(raw.background_url) && Object.keys(raw).length === (configs ? 3 : 2));
  const base = { theme_color: color, background_url: raw.background_url };
  if (!configs) return base;
  check(record(raw.custom));
  const custom: Record<string, Choice> = {};
  let showColor = false;
  let showBackground = false;
  for (const field of configs) {
    if ('bind' in field) {
      custom[field.field_name] = readChoice(field, raw.custom[field.field_name]);
    } else if (field.field_name === 'theme_color') {
      showColor = true;
      check(!field.select_options || Object.hasOwn(field.select_options, color));
    } else {
      showBackground = true;
    }
  }
  check(Object.keys(custom).length === Object.keys(raw.custom).length);
  check((showColor || color === 'default') && (showBackground || !base.background_url));
  return { ...base, custom };
}

export function hasBackground(target: AppearanceCard) {
  return !target.configs || target.configs.some((field) => field.field_name === 'background_url');
}

// Build a detached payload in declaration order. Never send metadata or hidden draft values.
export function formSettings(target: AppearanceCard, draft: EditableAppearance): EditableAppearance {
  const custom: Record<string, Choice> = {};
  const base: AppearanceSettings = { theme_color: 'default', background_url: '' };
  for (const field of target.configs ?? systemFields) {
    if ('bind' in field) {
      custom[field.field_name] = readChoice(field, draft.custom?.[field.field_name]);
    } else if (field.field_name === 'theme_color') {
      base.theme_color = draft.theme_color;
    } else {
      base.background_url = draft.background_url.trim();
    }
  }
  return target.configs ? { ...base, custom } : base;
}

export function appearanceFields(target: AppearanceCard, t: (key: string, values?: { label: string }) => string) {
  return (target.configs ?? systemFields).map((field) => {
    const name = field.field_name;
    if ('bind' in field) {
      const common = { field_name: name, label: field.label, ...(field.group ? { group: field.group } : {}) };
      if (field.field_type === 'switch') return { ...common, field_type: 'switch' };
      const choices = Object.entries(field.select_options).map(([key, text]) =>
        [key, key === field.default_value ? t('appearance.authorDefault', { label: text }) : text]);
      return {
        ...common, field_type: 'select', select_options: Object.fromEntries(choices),
        ...(field.enabled_by ? { enabled_by: field.enabled_by } : {}),
        ...(field.bind === 'glass.blur' ? { hint: t('appearance.glassHint') } : {}),
      };
    }
    if (field.field_name === 'theme_color') {
      return {
        field_name: name, field_type: 'select', label: t('appearance.color'),
        select_options: field.select_options ?? Object.fromEntries(appearanceColors.map((color) =>
          [color, t('appearance.colors.' + color)])),
      };
    }
    return { field_name: name, field_type: 'input', label: t('appearance.background'), placeholder: t('appearance.backgroundHint') };
  });
}

export interface AppearanceCard {
  settings: EditableAppearance;
  extension: Extension;
  configs?: Field[];
  kind: 'builtin' | 'json' | 'zip';
  id: string;
  expected: string;
  revision?: string;
  name?: string;
  version?: string;
  author?: string;
  description?: string;
}

interface DamagedPackage {
  kind: 'damaged';
  id: string;
  revision: string;
  expected: string;
  canDelete: boolean;
}

export type AppearanceTarget = AppearanceCard | DamagedPackage;
export interface AppearanceList {
  active: string | null;
  themes: AppearanceCard[];
  invalid: string[];
  invalidPackages: DamagedPackage[];
  zipStorage: 'ready' | 'read_only' | 'unavailable';
  saved?: boolean;
}

export type AppearanceAction =
  | ({ kind: 'upload' } & ThemeUpload)
  | { kind: 'activate'; target: AppearanceCard }
  | { kind: 'settings'; target: AppearanceCard; active: boolean; settings: EditableAppearance }
  | { kind: 'delete'; target: AppearanceTarget };

export class InvalidAppearanceData extends Error {}

function check(condition: unknown): asserts condition {
  if (!condition) throw new InvalidAppearanceData('Invalid appearance response');
}

function record(value: unknown): value is Record<string, unknown> {
  return !!value && typeof value === 'object' && !Array.isArray(value);
}

const validRevision = (value: unknown): value is string => typeof value === 'string' && /^[a-f0-9]{32}$/.test(value);
const validExpected = (value: unknown): value is string => typeof value === 'string' && /^[a-f0-9]{64}$/.test(value);
const zipId = /^[a-z][a-z0-9_-]{0,63}$/;
const version = /^(?:0|[1-9]\d{0,3})(?:\.(?:0|[1-9]\d{0,3})){2}$/;

// Only a validated document descriptor can select a module. Card refreshes never apply one.
export function readDescriptor(data: unknown): AppearanceDescriptor | null {
  if (!record(data) || Object.keys(data).length !== 3) return null;
  const { id, revision, extension } = data;
  if (typeof id !== 'string' || !validExtension(extension)) return null;
  if (revision === null) {
    if (extension !== 'none' || !/^[a-z0-9_-]+$/.test(id)) return null;
  } else if (id === 'default' || !zipId.test(id) || !validRevision(revision)) {
    return null;
  }
  return { id, revision, extension };
}

export function sameAppearance(a: AppearanceDescriptor | null, b: AppearanceDescriptor) {
  return a?.id === b.id && a.revision === b.revision && a.extension === b.extension;
}

export function applicationMode(
  current: AppearanceDescriptor | null, target: AppearanceDescriptor, forced: boolean, canReload: boolean,
) {
  if (forced) return 'forced';
  if (!current) return 'manual';
  if (sameAppearance(current, target) || (!hasScript(current.extension) && !hasScript(target.extension))) return 'apply';
  return canReload ? 'reload' : 'manual';
}

export function readUpdate(data: unknown, admin: boolean): ThemeUpdate {
  check(record(data) && data.requires_confirmation === true && validExpected(data.confirmation));
  const { id, name, from, to, active, revision, confirmation } = data;
  check(typeof id === 'string' && id.trim() && typeof name === 'string' && name.trim());
  check(typeof from === 'string' && from.trim() && typeof to === 'string' && to.trim() && from !== to);
  check(typeof active === 'boolean');
  if (admin) {
    check(id !== 'default' && zipId.test(id) && version.test(from) && version.test(to) && validRevision(revision));
    const { expected, from_extension, to_extension } = data;
    check(validExpected(expected) && validExtension(from_extension) && validExtension(to_extension));
    const reset = data.reset_fields;
    check(Array.isArray(reset) && reset.length <= maxFields && reset.every(fieldName) && new Set(reset).size === reset.length);
    return { id, name, from, to, active, revision, confirmation, reset_fields: [...reset], expected, from_extension, to_extension };
  }
  check(revision === null && id === name);
  return { id, name, from, to, active, revision, confirmation };
}

export function parseAppearances(data: unknown): AppearanceList {
  check(record(data) && Array.isArray(data.themes) && Array.isArray(data.invalid));
  const { active, zipStorage, invalid, invalidPackages } = data;
  check(zipStorage === 'ready' || zipStorage === 'read_only' || zipStorage === 'unavailable');
  check(Array.isArray(invalidPackages));
  const ids = new Set<string>();
  const revisions = new Set<string>();
  const themes = data.themes.map((raw: unknown): AppearanceCard => {
    check(record(raw) && typeof raw.id === 'string' && /^[a-z0-9_-]+$/.test(raw.id) && !ids.has(raw.id));
    const { id, kind, expected, revision, extension } = raw;
    ids.add(id);
    check(kind === 'builtin' || kind === 'json' || kind === 'zip');
    check((kind === 'builtin') === (id === 'default') && validExpected(expected));
    check(validExtension(extension) && (kind === 'zip' || extension === 'none'));
    const configs = raw.configs === undefined ? undefined : readFields(raw.configs, hasScript(extension));
    check(!configs || kind === 'zip');
    const card: AppearanceCard = { id, kind, expected, extension, settings: readSettings(raw.settings, configs) };
    if (configs) card.configs = configs;
    if (kind === 'zip') {
      check(zipStorage !== 'unavailable' && zipId.test(id) && validRevision(revision) && !revisions.has(revision));
      check(typeof raw.version === 'string' && version.test(raw.version));
      revisions.add(revision);
      card.revision = revision;
    } else {
      check(revision === undefined);
    }
    if (kind === 'builtin') {
      check(raw.name === 'Xboard' && typeof raw.version === 'string' && !!raw.version.trim());
      card.name = 'Xboard';
      card.version = raw.version;
    }
    if (kind !== 'builtin') {
      check(typeof raw.name === 'string' && raw.name.trim() !== '');
      card.name = raw.name;
      for (const key of ['version', 'author', 'description'] as const) {
        const value = raw[key];
        if (value === undefined) continue;
        check(typeof value === 'string');
        card[key] = value;
      }
    }
    return card;
  });
  check(ids.has('default') && (active === null || (typeof active === 'string' && ids.has(active))));
  check(invalid.every((id) => typeof id === 'string') && new Set(invalid).size === invalid.length);
  const seen = new Set<string>();
  const damaged = invalidPackages.map((raw: unknown): DamagedPackage => {
    check(record(raw) && typeof raw.id === 'string' && zipId.test(raw.id) && !ids.has(raw.id));
    const { id, revision, expected, canDelete } = raw;
    check(invalid.includes(id) && !seen.has(id) && zipStorage !== 'unavailable');
    check(validRevision(revision) && !revisions.has(revision) && validExpected(expected));
    check(typeof canDelete === 'boolean' && (!canDelete || zipStorage === 'ready'));
    seen.add(id);
    revisions.add(revision);
    return { kind: 'damaged', id, revision, expected, canDelete };
  });
  return { active, themes, invalid, invalidPackages: damaged, zipStorage };
}

export const isZip = (file: File) => /\.zip$/i.test(file.name);

function matches(a: AppearanceTarget, b: AppearanceTarget) {
  return a.id === b.id && a.kind === b.kind && a.expected === b.expected && a.revision === b.revision
    && (a.kind === 'damaged' || (b.kind !== 'damaged' && a.extension === b.extension && a.version === b.version));
}

export function readyAppearanceList(client: QueryClient) {
  const state = client.getQueryState<AppearanceList>(appearancesKey);
  if (state?.status === 'success' && state.fetchStatus === 'idle' && !state.isInvalidated && !state.data?.saved) {
    return state.data;
  }
}

// The list can start refreshing before or after the preflight returns.
// A pending or failed read suspends the review. Only a fresh mismatch invalidates it.
export function currentReviewFields(client: QueryClient, review: ThemeUpdate, t: (key: string) => string) {
  const list = readyAppearanceList(client);
  return list && reviewFields(list, review, t);
}

/** Review labels belong to the installed revision, including fields removed by the new ZIP. */
export function reviewFields(list: AppearanceList, review: ThemeUpdate, t: (key: string) => string) {
  if (list.saved || list.zipStorage !== 'ready' || (list.active === review.id) !== review.active) return null;
  const target = list.themes.find((item) => item.id === review.id);
  if (!target || target.kind !== 'zip' || target.revision !== review.revision
    || target.version !== review.from || target.name !== review.name || target.expected !== review.expected
    || target.extension !== review.from_extension || !validExtension(review.to_extension) || !review.reset_fields) return null;
  const fields = (target.configs ?? systemFields).map((item) => ({
    name: item.field_name,
    label: 'bind' in item ? item.label : t(item.field_name === 'theme_color' ? 'appearance.color' : 'appearance.background'),
  }));
  const labels: string[] = [];
  for (const key of review.reset_fields) {
    const item = fields.find((field) => field.name === key);
    if (!item) return null;
    const duplicate = fields.some((field) => field.name !== key && field.label === item.label);
    labels.push(duplicate ? item.label + ' (' + key + ')' : item.label);
  }
  return labels;
}

export function canWrite(list: AppearanceList, action: AppearanceAction) {
  if (list.saved) return false;
  const writable = list.zipStorage === 'ready';
  if (action.kind === 'upload') {
    const { file, review } = action;
    if (!review) return /\.json$/i.test(file.name) || (writable && isZip(file));
    return isZip(file) && reviewFields(list, review, (key) => key) !== null;
  }
  const target = action.target;
  if (action.kind === 'settings') {
    return validExpected(action.target.expected)
      && (action.target.kind !== 'zip' || writable || list.zipStorage === 'read_only')
      && (action.target.id === list.active) === action.active
      && list.themes.some((item) => matches(item, action.target) && !!item.settings);
  }
  if (target.id === list.active) return false;
  if (target.kind === 'damaged') {
    return writable && action.kind === 'delete' && target.canDelete
      && list.invalidPackages.some((item) => matches(item, target) && item.canDelete);
  }
  if (!list.themes.some((item) => matches(item, target))) return false;
  if (action.kind === 'activate') return target.kind !== 'zip' || writable || list.zipStorage === 'read_only';
  return target.kind === 'json' || (target.kind === 'zip' && writable);
}

function confirmedStyle(
  active: string, revision: string | null, extension: Extension, css: string,
  raw: unknown, configs?: Field[], expected?: EditableAppearance,
): ConfirmedStyle {
  const actual = readSettings(raw, configs);
  if (expected) {
    check(actual.theme_color === expected.theme_color && actual.background_url === expected.background_url);
    for (const [key, value] of Object.entries(actual.custom ?? {})) check(expected.custom?.[key] === value);
  }
  const settings: RuntimeAppearance = { theme_color: actual.theme_color, background_url: actual.background_url };
  for (const field of configs ?? []) {
    if ('bind' in field && field.bind.startsWith('script.') && actual.custom) {
      (settings.script ??= {})[field.bind.slice(7)] = actual.custom[field.field_name];
    }
  }
  return { active, revision, extension, css, settings };
}

export class InvalidAppearanceReview extends Error {}

export interface ConfirmedStyle {
  active: string;
  revision: string | null;
  extension: Extension;
  css: string;
  settings: RuntimeAppearance;
}

export function confirmWrite(action: AppearanceAction, data: unknown): ConfirmedStyle | ThemeUpdate | null {
  if (action.kind === 'upload' && isZip(action.file)) {
    const { review } = action;
    if (!review && data !== true) {
      try {
        return readUpdate(data, true);
      } catch {
        throw new InvalidAppearanceReview();
      }
    }
    if (review?.active) {
      check(record(data) && data.active === review.id && data.version === review.to);
      check(validRevision(data.revision) && data.revision !== review.revision);
      check(typeof data.css === 'string' && data.css.trim() !== '');
      check(validExtension(data.extension) && data.extension === review.to_extension);
      return confirmedStyle(review.id, data.revision, data.extension, data.css, data.settings);
    }
  }
  if (action.kind !== 'activate' && !(action.kind === 'settings' && action.active)) {
    check(data === true);
    return null;
  }
  const { id, revision, kind, extension } = action.target;
  check(record(data) && data.active === id && typeof data.css === 'string' && data.revision === revision);
  if (kind === 'builtin') check(data.css === '');
  if (kind === 'zip') check(validRevision(data.revision) && data.css.trim() !== '');
  check(validExtension(data.extension) && data.extension === extension);
  const expected = action.kind === 'settings' ? action.settings : action.target.settings;
  return confirmedStyle(id, revision ?? null, extension, data.css, data.settings, action.target.configs, expected);
}

export function writeTimeout(action: AppearanceAction) {
  return action.kind === 'upload' && isZip(action.file) ? 90_000 : 30_000;
}

export async function withDeadline<T>(ms: number, run: (signal: AbortSignal) => Promise<T>, parent?: AbortSignal): Promise<T> {
  const controller = new AbortController();
  const cancel = () => controller.abort(parent?.reason);
  parent?.throwIfAborted();
  parent?.addEventListener('abort', cancel, { once: true });
  const timer = setTimeout(() => controller.abort(new DOMException('Request timeout', 'TimeoutError')), ms);
  const signal = controller.signal;
  let onAbort: () => void;
  const cancelled = new Promise<never>((_, reject) => {
    onAbort = () => reject(signal.reason);
    signal.addEventListener('abort', onAbort, { once: true });
  });
  try {
    return await Promise.race([run(signal), cancelled]);
  } finally {
    clearTimeout(timer);
    signal.removeEventListener('abort', onAbort!);
    parent?.removeEventListener('abort', cancel);
  }
}
