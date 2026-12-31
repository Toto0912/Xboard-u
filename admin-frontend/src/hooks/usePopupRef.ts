import { useCallback, type Ref } from 'react';
import { enterPopup, stopAction } from '@/lib/motionActions';

const opened = new WeakSet<HTMLElement>();

// Radix attaches the content in a portal. A changed callback ref on the same
// open element must not replay its entry or replace the caller's cleanup.
export function usePopupRef(ref: Ref<HTMLDivElement>, kind: 'dialog' | 'dropdown') {
  return useCallback((node: HTMLDivElement | null) => {
    if (!node) return;
    if (!opened.has(node)) {
      opened.add(node);
      enterPopup(node, kind);
    }
    const cleanup = typeof ref === 'function' ? ref(node) : undefined;
    if (ref && typeof ref !== 'function') ref.current = node;
    return () => {
      stopAction(node);
      if (cleanup) cleanup();
      else if (typeof ref === 'function') ref(null);
      else if (ref) ref.current = null;
    };
  }, [kind, ref]);
}
