// Keep only short-lived animations started here. Never cancel component or chart feedback.
const actions = new Map<HTMLElement, Animation>();
const excluded = [
  '[data-xb-protected]', '[data-xb-danger]', '[data-xb-no-motion]', ':disabled', '[data-disabled]',
  '[aria-disabled="true"]', '[aria-busy="true"]', '[aria-invalid="true"]',
].join(',');

export function permits(effect: string) {
  const { xbMotion, xbFx } = document.documentElement.dataset;
  return !document.hidden && xbMotion === 'on' && !!xbFx?.split(' ').includes(effect);
}

export function stopAction(node: HTMLElement) {
  actions.get(node)?.cancel();
  actions.delete(node);
  delete node.dataset.xbRising;
}

export function stopActions() {
  actions.forEach((_, node) => stopAction(node));
}

export function trackAction(node: HTMLElement, animation: Animation) {
  actions.set(node, animation);
  const release = () => {
    if (actions.get(node) !== animation) return;
    actions.delete(node);
    delete node.dataset.xbRising;
  };
  void animation.finished.then(release, release);
}

function play(node: HTMLElement, effect: string, frames: Keyframe[], duration: number) {
  if (!node.isConnected || !permits(effect) || node.closest(excluded) || !node.animate) return;
  stopAction(node);
  try {
    if (effect === 'card') node.dataset.xbRising = '';
    trackAction(node, node.animate(frames, { id: `xb-${effect}`, duration, easing: 'ease-out' }));
  } catch {
    stopAction(node);
  }
}

export function enterPage(content: HTMLElement, path: string) {
  if (path === '/' && permits('card') && CSS.supports('translate', '0 4px')) {
    const cards = content.querySelectorAll<HTMLElement>('[data-xb-metric]');
    if (cards.length) {
      cards.forEach((node) => play(node, 'card', [{ translate: '0 4px' }, { translate: '0 0' }], 160));
      return;
    }
  }
  play(content, 'page', [{ opacity: 0.88 }, { opacity: 1 }], 150);
}

export function enterPopup(node: HTMLElement, kind: 'dialog' | 'dropdown') {
  play(node, kind, [{ opacity: 0.88 }, { opacity: 1 }], kind === 'dialog' ? 130 : 100);
}

export function sidebarBox(node: HTMLElement): Keyframe {
  const { width, marginTop, marginRight, marginBottom, marginLeft } = getComputedStyle(node);
  return { width, marginTop, marginRight, marginBottom, marginLeft };
}

export function resizeSidebar(node: HTMLElement, from: Keyframe) {
  stopAction(node);
  play(node, 'sidebar', [from, sidebarBox(node)], 180);
}
