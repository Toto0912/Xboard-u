import { useLayoutEffect } from 'react';
import * as Drawer from '@radix-ui/react-dialog';
import { useUiStore } from '@/stores/ui';
import { AppearanceBackground } from '@/components/theme/AppearanceBackground';
import { useDesktopSidebar, useMotionEntry, type WatchPath } from '@/hooks/useMotionEntry';
import { useAdminMotion } from '@/hooks/useAdminMotion';
import { PluginNavigation } from '@/plugins/PluginNavigation';
import { Outlet, useLocation } from 'react-router-dom';
import { CommandSearch } from '@/components/layout/CommandSearch';
import { Header } from '@/components/layout/Header';
import { Sidebar } from '@/components/layout/Sidebar';

export function AdminLayout({ watchPath }: { watchPath: WatchPath }) {
  const motion = useAdminMotion();
  const mobileOpen = useUiStore((s) => s.mobileSidebarOpen);
  const setMobileOpen = useUiStore((s) => s.setMobileSidebarOpen);
  const location = useLocation();
  const { content, ready } = useMotionEntry(location.pathname, motion.session, watchPath);
  const { sidebar, toggle } = useDesktopSidebar();

  // Also close on history navigation and when leaving the admin layout.
  useLayoutEffect(() => () => {
    if (useUiStore.getState().mobileSidebarOpen) setMobileOpen(false);
  }, [location, setMobileOpen]);

  return (
    <div data-xb="shell" className="relative isolate flex h-screen w-full overflow-hidden bg-background">
      <AppearanceBackground />
      {motion.layer && (
        <div data-xb-theme-layer="" inert aria-hidden="true" className="pointer-events-none absolute inset-0 -z-[1] overflow-hidden" />
      )}
      <PluginNavigation>
        <Drawer.Root open={mobileOpen} onOpenChange={setMobileOpen}>
          <Sidebar desktopRef={sidebar} />
          <div inert={mobileOpen} className="admin-workspace flex min-w-0 flex-1 flex-col overflow-hidden">
            <Header email={motion.email} motion={motion.controls} onToggleSidebar={toggle} />
            <main data-xb="content" className="flex-1 overflow-y-auto bg-muted/20 p-4 md:p-6">
              <div ref={content} className="mx-auto max-w-7xl">
                <Outlet context={ready} />
              </div>
            </main>
          </div>
        </Drawer.Root>
        <CommandSearch />
      </PluginNavigation>
    </div>
  );
}
