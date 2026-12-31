import { useState } from 'react';
import { create } from 'zustand';
import type { AppearanceSettings } from '@/lib/appearance';

const useBackgroundUrl = create(() => '');

export function applyAppearanceSettings(settings?: AppearanceSettings | null) {
  const root = document.documentElement;
  if (settings && settings.theme_color !== 'default') root.dataset.xbColor = settings.theme_color;
  else delete root.dataset.xbColor;
  useBackgroundUrl.setState(settings?.background_url ?? '');
}

export function AppearanceBackground() {
  const url = useBackgroundUrl();
  return url ? <BackgroundImage key={url} url={url} /> : null;
}

function BackgroundImage({ url }: { url: string }) {
  const [loaded, setLoaded] = useState(false);
  // Keep the native theme underneath until this particular image loads. Never copy the URL into CSS.
  return (
    <div aria-hidden="true" hidden={!loaded} className="pointer-events-none absolute inset-0 -z-10 bg-background">
      <img alt="" referrerPolicy="no-referrer" src={url} decoding="async"
        className="h-full w-full object-cover" onLoad={() => setLoaded(true)} onError={() => setLoaded(false)} />
      <div className="absolute inset-0 bg-background/60 dark:bg-background/50" />
    </div>
  );
}
