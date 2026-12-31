import { adminApiRequest } from '@/lib/api';
import {
  confirmWrite, parseAppearances, readUpdate, withDeadline, writeTimeout,
  type AppearanceAction, type ThemeUpload,
} from '@/lib/appearance';

export interface ThemeConfigField {
  label: string;
  placeholder?: string;
  field_name: string;
  field_type: 'select' | 'input' | 'textarea' | string;
  select_options?: Record<string, string>;
  default_value?: string;
}

export interface ThemeInfo {
  name: string;
  description?: string;
  version?: string;
  configs?: ThemeConfigField[];
  can_delete: boolean;
  is_system: boolean;
}

export interface ThemesPayload {
  themes: Record<string, ThemeInfo>;
  active: string;
}

export async function getThemes(): Promise<ThemesPayload> {
  const res = await adminApiRequest<ThemesPayload>('/theme/getThemes');
  return res.data;
}

export async function getThemeConfig(name: string, signal: AbortSignal): Promise<Record<string, unknown>> {
  const res = await adminApiRequest<Record<string, unknown>>('/theme/getThemeConfig', {
    method: 'POST',
    signal,
    silentError: true,
    body: { name },
  });
  return res.data || {};
}

export async function saveThemeConfig(
  name: string,
  config: Record<string, unknown>,
): Promise<Record<string, unknown>> {
  const res = await adminApiRequest<Record<string, unknown>>('/theme/saveThemeConfig', {
    method: 'POST',
    silentError: true,
    body: { name, config },
  });
  return res.data || {};
}

export async function activateTheme(name: string): Promise<boolean> {
  const res = await adminApiRequest<boolean>('/config/save', {
    method: 'POST',
    body: { frontend_theme: name },
  });
  return res.data;
}

function uploadForm({ file, review }: ThemeUpload) {
  const body = new FormData();
  body.append('file', file);
  if (review) body.append('confirmation', review.confirmation);
  return body;
}

export function uploadTheme(upload: ThemeUpload) {
  return withDeadline(90_000, async (signal) => {
    const { data } = await adminApiRequest('/theme/upload', {
      method: 'POST', body: uploadForm(upload), signal, silentError: true,
    });
    if (data === true) return null;
    if (upload.review) throw new Error('Invalid theme update response');
    return readUpdate(data, false);
  });
}

export async function deleteTheme(name: string): Promise<boolean> {
  const res = await adminApiRequest<boolean>('/theme/delete', {
    method: 'POST',
    body: { name },
  });
  return res.data;
}

export async function getAppearances(signal: AbortSignal, current: () => boolean) {
  if (!current()) throw new Error('Session changed');
  try {
    const data = await withDeadline(12_000, async (requestSignal) => {
      const response = await adminApiRequest('/theme/appearance', { signal: requestSignal, silentError: true });
      return response.data;
    }, signal);
    if (!current()) throw new Error('Session changed');
    return parseAppearances(data);
  } catch (error) {
    // A late error must not replace a different administrator's list either.
    if (!current()) throw new Error('Session changed');
    throw error;
  }
}

export function writeAppearance(action: AppearanceAction) {
  let body: FormData | Record<string, unknown>;
  if (action.kind === 'upload') {
    body = uploadForm(action);
    if (action.review?.reset_fields?.length) body.append('accept_resets', '1');
    if (action.review?.to_extension && action.review.to_extension !== 'none') body.append('accept_extension', '1');
  } else {
    const { id, revision, expected } = action.target;
    body = { id, revision, expected };
    if (action.kind === 'settings') body.settings = action.settings;
    if (action.kind === 'activate' && action.target.extension !== 'none') body.accept_extension = '1';
  }
  return withDeadline(writeTimeout(action), async (signal) => {
    const { data } = await adminApiRequest('/theme/appearance/' + action.kind, {
      method: 'POST', body, signal, silentError: true,
    });
    return confirmWrite(action, data);
  });
}
