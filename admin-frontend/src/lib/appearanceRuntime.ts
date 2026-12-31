import { toast } from 'sonner';
import i18n from '@/i18n';
import { applyAppearanceSettings } from '@/components/theme/AppearanceBackground';
import { appearanceApplied } from '@/lib/adminMotion';
import {
  hasMotionCss, hasScript, readDescriptor, sameAppearance,
  type AppearanceDescriptor, type ConfirmedStyle,
} from '@/lib/appearance';
import { getPanelSettings } from '@/lib/settings';
import { getStoredToken } from '@/lib/storage';
import { useAuthStore } from '@/stores/auth';

const stylesheet = () => document.getElementById('xboard-admin-appearance');
export const forcedAppearance = () => !!stylesheet()?.hasAttribute('data-temporary-default')
  || new URLSearchParams(location.search).getAll('appearance').includes('default');

// Document lifetime, independent of tabs, routes, React mounts and the motion switch.
let applied: AppearanceDescriptor | null = null;
let scriptStarted = false;
let sheet: HTMLLinkElement | null = null;
let sheetFailurePending = false;
let navigating = false;

export const currentAppearance = () => applied;
export const isNavigating = () => navigating;

export function initAppearance() {
  const settings = getPanelSettings();
  const forced = forcedAppearance();
  applied = forced ? null : readDescriptor(settings.appearanceExtension);
  applyAppearanceSettings(forced ? null : settings.appearance);
  window.addEventListener('pagehide', pause);
  window.addEventListener('pageshow', (event) => {
    if (!event.persisted) return;
    navigating = false;
    if (scriptStarted) reloadAdminSession();
  });
}

export function recoveryAddress() {
  const url = new URL(location.href);
  url.searchParams.set('appearance', 'default');
  url.hash = '/config/theme';
  return url.href;
}

function publishPlayback(on: boolean) {
  const root = document.documentElement.dataset;
  const changed = (root.xbThemeMotion === 'on') !== on;
  root.xbThemeMotion = on ? 'on' : 'off';
  if (changed) window.dispatchEvent(new Event('xb:theme-motion-change'));
}

function pause() {
  if (sheet) sheet.media = 'not all';
  publishPlayback(false);
}

function removeSheet() {
  sheet?.remove();
  sheet = null;
  sheetFailurePending = false;
}

// Even without a theme script, the old document holds the previous account's query cache.
export function reloadAdminSession() {
  reloadDocument(getStoredToken() ? 'current' : 'sign-in');
}

// Changing just the hash or removing an in-flight module cannot unload its code.
export function reloadDocument(destination: 'current' | 'sign-in' | 'expired' | 'exit-default' = 'current') {
  if (navigating) return;
  navigating = true;
  const url = new URL(location.href);
  if (destination === 'exit-default') url.searchParams.delete('appearance', 'default');
  if (destination === 'sign-in' || destination === 'expired') {
    const path = url.hash.slice(1) || '/';
    url.hash = destination === 'expired' && /^\/(?!\/|sign-in)/.test(path)
      ? '/sign-in?redirect=' + encodeURIComponent(path) : '/sign-in';
  }
  pause();
  removeSheet();
  if (url.href !== location.href) history.replaceState(history.state, '', url);
  location.reload();
}

export function leaveAdmin(destination: 'current' | 'sign-in' | 'expired' = 'current') {
  if (scriptStarted) reloadDocument(destination);
  else {
    pause();
    removeSheet();
  }
  return navigating;
}

export function manualReload() {
  if (window.confirm(i18n.t('appearance.reloadCheck'))) reloadDocument();
}

function failure(file: 'theme.js' | 'motion.css', node: HTMLElement, target: AppearanceDescriptor) {
  if (navigating || !node.isConnected || !sameAppearance(applied, target) || forcedAppearance()) return;
  if (file === 'motion.css') {
    if (node !== sheet) return;
    // Keep the failed link so resuming playback never retries a download on its own.
    sheetFailurePending = sheet.media !== 'all' || document.hidden;
    if (sheetFailurePending) return;
  }
  toast.error(i18n.t('appearance.loadFailed', { file }), {
    id: 'appearance-load-' + file, duration: 12000,
    action: { label: i18n.t('appearance.reload'), onClick: manualReload },
    cancel: { label: i18n.t('appearance.recover'), onClick: () => window.open(recoveryAddress(), '_blank', 'noopener,noreferrer') },
  });
}

// Called after React has committed the decorative layer. No cleanup on a StrictMode effect replay.
export function syncExtensions(theme: AppearanceDescriptor | null, visible: boolean, play: boolean) {
  if (navigating) return;
  const token = useAuthStore.getState().token;
  if (!theme || !sameAppearance(applied, theme) || forcedAppearance() || !token || token !== getStoredToken()) {
    pause();
    removeSheet();
    return;
  }
  if (!visible || document.hidden) return pause();
  if (sheet) {
    sheet.media = play ? 'all' : 'not all';
    if (play && sheetFailurePending) failure('motion.css', sheet, theme);
  }
  publishPlayback(play);
  if (!theme.revision || theme.extension === 'none' || navigating) return;
  const base = '/_xb/appearance/' + theme.revision + '/ext/';
  if (hasMotionCss(theme.extension) && play && !sheet) {
    const link = document.createElement('link');
    link.rel = 'stylesheet';
    link.media = 'all';
    link.href = base + 'motion.css';
    link.addEventListener('error', () => failure('motion.css', link, theme), { once: true });
    sheet = link;
    document.head.append(link);
  }
  if (hasScript(theme.extension) && !scriptStarted) {
    const script = document.createElement('script');
    script.type = 'module';
    script.src = base + 'theme.js';
    script.addEventListener('error', () => failure('theme.js', script, theme), { once: true });
    scriptStarted = true;
    document.head.append(script);
  }
}

export function applyStyle(target: AppearanceDescriptor, result: ConfirmedStyle) {
  const host = stylesheet();
  if (!host || navigating || forcedAppearance()) return false;
  if (!sameAppearance(applied, target)) removeSheet();
  host.textContent = result.css;
  applyAppearanceSettings(result.settings);
  applied = target;
  if (window.settings) {
    window.settings.appearanceExtension = target;
    window.settings.appearance = result.settings;
  }
  window.dispatchEvent(new Event(appearanceApplied));
  return true;
}
