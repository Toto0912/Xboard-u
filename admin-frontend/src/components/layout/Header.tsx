import * as Drawer from '@radix-ui/react-dialog';
import { usePluginNavigation } from '@/plugins/PluginNavigation';
import { leaveAdmin, reloadAdminSession } from '@/lib/appearanceRuntime';
import { getStoredToken } from '@/lib/storage';
import { useTranslation } from 'react-i18next';
import { useLocation, useNavigate } from 'react-router-dom';
import {
  LogOut,
  Menu,
  PanelLeft,
  Search,
  User,
} from 'lucide-react';
import { toast } from 'sonner';
import { FLAT_NAV_ITEMS } from '@/config/navigation';
import type { MotionControls } from '@/hooks/useAdminMotion';
import { useAuthStore } from '@/stores/auth';
import { useUiStore } from '@/stores/ui';
import { PreferenceControls } from '@/components/layout/PreferenceControls';
import { Button } from '@/components/ui/button';
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';

export function Header({ email, motion, onToggleSidebar }: {
  email?: string; motion: MotionControls; onToggleSidebar: () => void;
}) {
  const { t } = useTranslation();
  const location = useLocation();
  const navigate = useNavigate();
  const logout = useAuthStore((s) => s.logout);
  const { setSearchOpen } = useUiStore();

  const { current: plugin, failed } = usePluginNavigation();
  const pluginTitle = failed ? undefined : plugin.page?.title ?? plugin.menu?.title;
  const currentItem = FLAT_NAV_ITEMS.find((item) => item.href === location.pathname);

  const handleLogout = () => {
    // A newer account in another tab must keep its credentials.
    if (getStoredToken() !== useAuthStore.getState().token) {
      reloadAdminSession();
      return;
    }
    logout();
    if (leaveAdmin('sign-in')) return;
    toast.success(t('common.signedOut'));
    void navigate('/sign-in', { replace: true });
  };

  return (
    <header data-xb="header" className="flex h-14 shrink-0 items-center justify-between border-b bg-background/95 px-4 backdrop-blur supports-[backdrop-filter]:bg-background/75">
      <div className="flex items-center gap-2.5 min-w-0">
        <Drawer.Trigger asChild>
          <Button variant="ghost" size="icon" className="lg:hidden" aria-label="Open menu">
            <Menu className="h-4 w-4" />
          </Button>
        </Drawer.Trigger>

        <Button
          variant="ghost"
          size="icon"
          className="hidden lg:inline-flex"
          onClick={onToggleSidebar}
          aria-label="Toggle sidebar"
        >
          <PanelLeft className="h-4 w-4" />
        </Button>

        <div className="flex items-center gap-1.5 text-sm truncate">
          {(currentItem?.groupTitleKey || pluginTitle) && (
            <>
              <span className="hidden text-muted-foreground sm:inline">
                {t(currentItem?.groupTitleKey ?? 'nav.systemManagement')}
              </span>
              <span className="hidden text-muted-foreground sm:inline">/</span>
            </>
          )}
          <span className="font-medium truncate">
            {currentItem ? t(currentItem.titleKey) : pluginTitle ?? t('common.appName')}
          </span>
        </div>
      </div>

      <div className="flex items-center gap-2">
        <Button
          variant="outline"
          size="sm"
          className="h-8 gap-2 px-2.5 text-xs text-muted-foreground"
          onClick={() => setSearchOpen(true)}
        >
          <Search className="h-3.5 w-3.5" />
          <span className="hidden sm:inline">{t('search.shortcutLabel')}</span>
          <kbd className="hidden rounded border bg-muted px-1.5 py-0.5 font-mono text-[10px] sm:inline">
            {t('search.shortcutKey')}
          </kbd>
        </Button>

        <PreferenceControls motion={motion} />

        <DropdownMenu>
          <DropdownMenuTrigger asChild>
            <Button variant="ghost" size="icon" aria-label="Account">
              <User className="h-4 w-4" />
            </Button>
          </DropdownMenuTrigger>
          <DropdownMenuContent align="end">
            <div
              className="max-w-[240px] truncate px-2.5 py-1.5 text-xs font-medium text-foreground"
              title={email || undefined}
            >
              {email || '—'}
            </div>
            <DropdownMenuSeparator />
            <DropdownMenuItem onClick={handleLogout} className="text-destructive focus:text-destructive">
              <LogOut className="h-3.5 w-3.5" />
              <span>{t('common.signOut')}</span>
            </DropdownMenuItem>
          </DropdownMenuContent>
        </DropdownMenu>
      </div>
    </header>
  );
}
