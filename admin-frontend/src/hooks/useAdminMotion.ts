import { useCallback, useLayoutEffect, useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import i18n from '@/i18n';
import { useAuthStore } from '@/stores/auth';
import { currentAppearance, forcedAppearance, reloadAdminSession, syncExtensions } from '@/lib/appearanceRuntime';
import { getStoredToken } from '@/lib/storage';
import { getPanelSettings } from '@/lib/settings';
import { apiRequest } from '@/lib/api';
import {
  appearanceApplied, noMotion, playback, preferenceKey, readChoice, readPresets, saveChoice,
  type MotionChoice,
} from '@/lib/adminMotion';

interface Account {
  email?: string;
  admin_preference_id?: string;
}

function matchesSession(token: string | null) {
  return Boolean(token && token === useAuthStore.getState().token && token === getStoredToken());
}

function useAccountChoice() {
  const client = useQueryClient();
  const token = useAuthStore((state) => state.token);
  const [changed, setChanged] = useState(false);
  const [choice, setChoice] = useState<MotionChoice>();
  const [visible, setVisible] = useState(!document.hidden);
  const check = useCallback(() => {
    if (!changed && matchesSession(token)) return true;
    reloadAdminSession();
    setChanged(true);
    setChoice(undefined);
    void client.cancelQueries({ queryKey: ['admin-account-info', token], exact: true });
    return false;
  }, [changed, client, token]);

  const account = useQuery({
    queryKey: ['admin-account-info', token],
    queryFn: async ({ signal }) => {
      if (!matchesSession(token)) throw new Error('Session changed');
      const res = await apiRequest<Account>('/user/info', { silentError: true, signal });
      signal.throwIfAborted();
      if (!matchesSession(token)) throw new Error('Session changed');
      return res.data;
    },
    enabled: Boolean(token) && !changed,
    staleTime: 5 * 60 * 1000,
  });
  const key = account.isSuccess && !changed
    ? preferenceKey(getPanelSettings().base_url, account.data?.admin_preference_id)
    : null;

  useLayoutEffect(() => {
    if (changed) return;
    function sync() {
      if (!check()) return;
      if (key) {
        const fresh = readChoice(key);
        setChoice((prev) => prev?.key === key && prev.temporary ? prev : fresh);
      }
    }
    function storage(event: StorageEvent) {
      if (event.key === null || event.key === 'XBOARD_ACCESS_TOKEN' || event.key === key) sync();
    }
    function resume() {
      sync();
      setVisible(!document.hidden);
    }
    const hide = () => setVisible(false);
    window.addEventListener('storage', storage);
    window.addEventListener('pageshow', resume);
    window.addEventListener('pagehide', hide);
    document.addEventListener('visibilitychange', resume);
    resume();
    return () => {
      window.removeEventListener('storage', storage);
      window.removeEventListener('pageshow', resume);
      window.removeEventListener('pagehide', hide);
      document.removeEventListener('visibilitychange', resume);
    };
  }, [key, check, changed]);

  const confirmed = !!key && choice?.key === key;
  const pending = !changed && !confirmed && (account.isPending || account.isFetching || Boolean(key));
  return {
    email: changed ? undefined : account.data?.email,
    visible, pending, changed, confirmed,
    enabled: confirmed && choice.enabled,
    temporary: confirmed && choice.temporary,
    retry: () => {
      if (changed) window.location.reload();
      else if (check() && account.fetchStatus === 'idle') void account.refetch({ cancelRefetch: false });
    },
    setEnabled: (enabled: boolean) => {
      if (confirmed && check()) setChoice(saveChoice(key, enabled));
    },
  };
}

function useAppliedPresets() {
  const [applied, setApplied] = useState({ presets: noMotion, blocked: true, descriptor: currentAppearance() });
  useLayoutEffect(() => {
    function read() {
      try {
        const host = document.getElementById('xboard-admin-appearance');
        if (!host) throw new Error('Missing appearance stylesheet');
        const blocked = forcedAppearance();
        const style = getComputedStyle(document.documentElement);
        const presets = blocked ? noMotion : readPresets((key) => style.getPropertyValue(key));
        setApplied({ presets, blocked, descriptor: currentAppearance() });
      } catch {
        setApplied({ presets: noMotion, blocked: true, descriptor: null });
        toast.warning(i18n.t('theme.reloadAppearance'), { id: 'motion-reload' });
      }
    }
    read();
    window.addEventListener(appearanceApplied, read);
    return () => window.removeEventListener(appearanceApplied, read);
  }, []);
  return applied;
}

function useAccessibility() {
  const [state, setState] = useState({ reduced: false, stopped: true, solid: false });
  useLayoutEffect(() => {
    const reduced = matchMedia('(prefers-reduced-motion: reduce)');
    const forced = matchMedia('(forced-colors: active)');
    const print = matchMedia('print');
    const solid = matchMedia('(prefers-reduced-transparency: reduce)');
    const media = [reduced, forced, print, solid];
    const update = () => setState({
      reduced: reduced.matches, stopped: forced.matches || print.matches, solid: solid.matches,
    });
    update();
    media.forEach((m) => m.addEventListener('change', update));
    return () => media.forEach((m) => m.removeEventListener('change', update));
  }, []);
  return state;
}

export function useAdminMotion() {
  const account = useAccountChoice();
  const { presets, blocked, descriptor } = useAppliedPresets();
  const { reduced, stopped, solid } = useAccessibility();
  const verified = account.confirmed && !blocked ? descriptor : null;
  const { permission, session, interactions, custom } = playback(presets, {
    pending: account.pending, enabled: account.enabled, visible: account.visible,
    blocked, reduced, stopped, solid,
  });

  useLayoutEffect(() => {
    const root = document.documentElement.dataset;
    root.xbMotion = permission;
    if (interactions) root.xbFx = interactions;
    return () => {
      delete root.xbFx;
      delete root.xbMotion;
    };
  }, [permission, interactions]);

  useLayoutEffect(() => {
    syncExtensions(verified, account.visible && !stopped, custom);
  }, [verified, account.visible, stopped, custom]);

  const unavailable = !account.confirmed && !account.pending;
  const reason = account.changed ? 'sessionChanged'
    : unavailable ? 'accountFailed'
      : account.pending ? 'checkingAccount'
        : reduced ? 'reduced' : blocked ? 'forcedDefault' : account.temporary ? 'temporary' : null;
  return {
    email: account.email,
    layer: !!verified && verified.extension !== 'none',
    session,
    controls: {
      enabled: account.enabled,
      disabled: !account.confirmed || reduced || blocked,
      reason,
      retry: unavailable ? account.retry : undefined,
      setEnabled: account.setEnabled,
    },
  };
}

export type MotionControls = ReturnType<typeof useAdminMotion>['controls'];
