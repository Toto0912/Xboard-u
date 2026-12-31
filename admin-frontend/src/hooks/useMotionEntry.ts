import { useCallback, useLayoutEffect, useRef } from 'react';
import type { Presets } from '@/lib/adminMotion';
import { enterPage, permits, resizeSidebar, sidebarBox, stopAction, stopActions } from '@/lib/motionActions';
import { useUiStore } from '@/stores/ui';

export type WatchPath = (visit: (pathname: string) => void) => () => void;

// React may retain the previous route while its successor suspends. Observe
// the router's commit before React paints so a later opt-in cannot arm it.
export function useMotionEntry(pathname: string, session: Presets | null, watchPath: WatchPath) {
  const content = useRef<HTMLDivElement>(null);
  const previous = useRef(pathname);
  const pending = useRef<string | null>(null);

  useLayoutEffect(() => watchPath((path) => {
    if (previous.current === path) return;
    previous.current = path;
    pending.current = path !== pathname && (permits('page') || permits('card')) ? path : null;
    const node = content.current;
    if (node) {
      stopAction(node);
      node.querySelectorAll<HTMLElement>('[data-xb-rising]').forEach(stopAction);
    }
  }), [watchPath, pathname]);

  useLayoutEffect(() => () => {
    pending.current = null;
    stopActions();
  }, [session]);

  const ready = useCallback((path: string, valid: boolean) => {
    if (pending.current !== path) return;
    pending.current = null;
    if (valid && content.current) enterPage(content.current, path);
  }, []);
  return { content, ready };
}

// Record the visible box only on a deliberate desktop toggle. Changes to the
// theme, persisted state, or breakpoint must never start this transition.
export function useDesktopSidebar() {
  const sidebar = useRef<HTMLElement>(null);
  const collapsed = useUiStore((s) => s.sidebarCollapsed);
  const start = useRef<Keyframe | null>(null);

  function toggle() {
    const node = sidebar.current;
    start.current = node && permits('sidebar') ? sidebarBox(node) : null;
    useUiStore.getState().toggleSidebarCollapsed();
  }

  useLayoutEffect(() => {
    const node = sidebar.current;
    const from = start.current;
    start.current = null;
    if (!node || !from) return;
    const desktop = matchMedia('(min-width: 64rem)');
    if (!desktop.matches) return;
    resizeSidebar(node, from);
    const cancel = () => stopAction(node);
    desktop.addEventListener('change', cancel);
    return () => {
      desktop.removeEventListener('change', cancel);
      cancel();
    };
  }, [collapsed]);

  return { sidebar, toggle };
}
