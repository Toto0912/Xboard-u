import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import '@/index.css';
import '@/i18n';
import App from '@/App';
import { initAppearance } from '@/lib/appearanceRuntime';
import { applyThemeToDocument, useUiStore } from '@/stores/ui';

applyThemeToDocument(useUiStore.getState().theme);
initAppearance();

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <App />
  </StrictMode>,
);
