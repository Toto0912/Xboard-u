import { useEffect, useLayoutEffect, useRef, useState, type CSSProperties, type Ref } from 'react';
import { permits, stopAction, trackAction } from '@/lib/motionActions';
import { useTranslation } from 'react-i18next';
import { Link, NavLink, useLocation } from 'react-router-dom';
import * as Drawer from '@radix-ui/react-dialog';
import * as Collapsible from '@radix-ui/react-collapsible';
import { ChevronDown, ChevronRight, FileText, Folder, Plug, Settings, Users, X } from 'lucide-react';
import { usePluginNavigation } from '@/plugins/PluginNavigation';
import type { PluginMenu } from '@/plugins/registry';
import { ADMIN_NAVIGATION, isNavGroup, type NavGroupItem, type NavLeafItem } from '@/config/navigation';
import { getPanelSettings } from '@/lib/settings';
import { cn } from '@/lib/utils';
import { useUiStore } from '@/stores/ui';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';

const PROJECT_GITHUB_URL = 'https://github.com/Toto0912/Xboard-u';

const pluginIcons = new Map([
  ['file-text', FileText], ['folder', Folder], ['settings', Settings], ['users', Users],
]);

function PluginLink({ item, collapsed, onNavigate }: {
  item: PluginMenu; collapsed: boolean; onNavigate?: () => void;
}) {
  const { current, menus } = usePluginNavigation();
  const duplicate = menus.some((menu) => menu.title === item.title && menu.name !== item.name);
  const label = item.label ?? (duplicate ? item.name : undefined);
  const active = current.menu?.href === item.href;
  const Icon = pluginIcons.get(item.icon ?? '') ?? Plug;
  const link = (
    <Link
      data-xb="menu-item"
      data-xb-collapsed={collapsed || undefined}
      to={item.href}
      onClick={onNavigate}
      aria-label={item.title}
      title={duplicate ? item.name : item.description}
      aria-current={active ? 'page' : undefined}
      className={cn(
        'flex items-center rounded-md transition-colors',
        collapsed ? 'mx-auto h-9 w-9 justify-center' : 'gap-2.5 px-2.5 py-1.5 text-sm',
        active
          ? 'bg-primary text-primary-foreground font-medium shadow-xs'
          : 'text-sidebar-foreground/80 hover:bg-sidebar-accent hover:text-sidebar-accent-foreground',
      )}
    >
      <Icon className="h-4 w-4 shrink-0" />
      {!collapsed && <span className="truncate">{item.title}</span>}
      {!collapsed && label && <span className="ml-auto max-w-[45%] truncate text-xs">{label}</span>}
    </Link>
  );
  return collapsed ? (
    <Tooltip delayDuration={150}>
      <TooltipTrigger asChild>{link}</TooltipTrigger>
      <TooltipContent side="right">{item.title} {label}</TooltipContent>
    </Tooltip>
  ) : link;
}

function SidebarGroup({
  group,
  collapsed,
  onNavigate,
}: {
  group: NavGroupItem;
  collapsed: boolean;
  onNavigate?: () => void;
}) {
  const { t } = useTranslation();
  const location = useLocation();
  const { menus, current } = usePluginNavigation();
  const mobileOpen = useUiStore((s) => s.mobileSidebarOpen);
  const children = group.children.flatMap<NavLeafItem | PluginMenu>((item) =>
    item.id === 'plugin-management' && (!mobileOpen || onNavigate) ? [item, ...menus] : [item]);
  const hasActiveChild = children.some((c) =>
    'title' in c ? current.menu?.href === c.href : c.href === location.pathname);
  const [open, setOpen] = useState(true);
  const GroupIcon = group.icon;
  const body = useRef<HTMLDivElement>(null);
  const [startHeight, setStartHeight] = useState<number | null>(null);
  const moving = startHeight !== null;

  function toggle(next: boolean) {
    // A plugin may have added rows since the last Radix measurement.
    const node = body.current;
    setStartHeight(node && permits('menu') ? node.getBoundingClientRect().height : null);
    setOpen(next);
  }

  useLayoutEffect(() => {
    if (!moving) return;
    const node = body.current;
    let current = true;
    const done = () => { if (current) setStartHeight(null); };
    // Radix temporarily disables animation while measuring. Track the animation
    // after that commit, not the transient one that was just cancelled.
    queueMicrotask(() => {
      if (!current) return;
      const slide = node?.getAnimations?.().find((item) =>
        'animationName' in item && item.animationName === (open ? 'xb-menu-open' : 'xb-menu-close'));
      if (!node || !slide) return done();
      trackAction(node, slide);
      void slide.finished.then(done, done);
    });
    return () => {
      current = false;
      if (node) stopAction(node);
    };
  }, [moving, open, collapsed]);

  if (collapsed) {
    return (
      <div className="space-y-1 py-1">
        {children.map((child) => {
          if ('title' in child) {
            return <PluginLink key={child.id} item={child} collapsed={collapsed} onNavigate={onNavigate} />;
          }
          const Icon = child.icon;
          const active = location.pathname === child.href;
          return (
            <Tooltip key={child.id} delayDuration={150}>
              <TooltipTrigger asChild>
                <NavLink
                  data-xb="menu-item"
                  data-xb-collapsed={collapsed || undefined}
                  to={child.href}
                  onClick={onNavigate}
                  className={cn(
                    'mx-auto flex h-9 w-9 items-center justify-center rounded-md transition-colors',
                    active
                      ? 'bg-primary text-primary-foreground'
                      : 'text-sidebar-foreground/75 hover:bg-sidebar-accent hover:text-sidebar-accent-foreground',
                  )}
                >
                  <Icon className="h-4 w-4" />
                </NavLink>
              </TooltipTrigger>
              <TooltipContent side="right">{t(child.titleKey)}</TooltipContent>
            </Tooltip>
          );
        })}
      </div>
    );
  }

  return (
    <Collapsible.Root open={open} onOpenChange={toggle} className="space-y-0.5">
      <Collapsible.Trigger
        data-xb="menu-group"
        data-active={hasActiveChild || undefined}
        className={cn(
          'flex w-full items-center justify-between rounded-md px-2.5 py-2 text-xs font-medium tracking-wide transition-colors cursor-pointer',
          hasActiveChild
            ? 'text-foreground'
            : 'text-muted-foreground hover:bg-sidebar-accent hover:text-sidebar-accent-foreground',
        )}
      >
        <span className="flex items-center gap-2.5">
          <GroupIcon className="h-4 w-4 shrink-0" />
          <span>{t(group.titleKey)}</span>
        </span>
        {open ? <ChevronDown className="h-3.5 w-3.5" /> : <ChevronRight className="h-3.5 w-3.5" />}
      </Collapsible.Trigger>
      <Collapsible.Content
        ref={body}
        forceMount={moving || undefined}
        data-xb-slide={moving || undefined}
        style={moving ? { '--xb-menu-from': String(startHeight) + 'px' } as CSSProperties : undefined}
        inert={!open}
        className="space-y-0.5 pl-3"
      >
        {children.map((child) => {
          if ('title' in child) {
            return <PluginLink key={child.id} item={child} collapsed={collapsed} onNavigate={onNavigate} />;
          }
          const Icon = child.icon;
          return (
            <NavLink
              data-xb="menu-item"
              data-xb-collapsed={collapsed || undefined}
              key={child.id}
              to={child.href}
              onClick={onNavigate}
              className={({ isActive }) =>
                cn(
                  'flex items-center gap-2.5 rounded-md px-2.5 py-1.5 text-sm transition-colors',
                  isActive
                    ? 'bg-primary text-primary-foreground font-medium shadow-xs'
                    : 'text-sidebar-foreground/80 hover:bg-sidebar-accent hover:text-sidebar-accent-foreground',
                )
              }
            >
              <Icon className="h-4 w-4 shrink-0" />
              <span className="truncate">{t(child.titleKey)}</span>
            </NavLink>
          );
        })}
      </Collapsible.Content>
    </Collapsible.Root>
  );
}

function SidebarContent({
  collapsed,
  onNavigate,
  showCloseButton,
}: {
  collapsed: boolean;
  onNavigate?: () => void;
  showCloseButton?: boolean;
}) {
  const { t } = useTranslation();
  const { title, version, logo } = getPanelSettings();
  const displayVersion = version
    ? version.startsWith('v')
      ? version
      : `v${version}`
    : 'v2.5.4';
  const setMobileOpen = useUiStore((s) => s.setMobileSidebarOpen);

  return (
    <div className="flex h-full min-h-0 flex-col">
      <div
        className={cn(
          'flex h-14 items-center border-b border-sidebar-border px-3',
          collapsed ? 'justify-center' : 'justify-between',
        )}
      >
        <NavLink to="/" onClick={onNavigate} className="flex items-center gap-2.5 overflow-hidden">
          {logo ? (
            <img src={logo} alt={title} className="h-7 w-7 rounded-md object-contain shrink-0" />
          ) : (
            <div className="flex h-7 w-7 shrink-0 items-center justify-center rounded-md bg-primary text-xs font-bold text-primary-foreground">
              {(title || 'X').slice(0, 1).toUpperCase()}
            </div>
          )}
          {!collapsed && <span className="truncate text-sm font-semibold tracking-tight">{title}</span>}
        </NavLink>
        {showCloseButton && (
          <button
            type="button"
            onClick={() => setMobileOpen(false)}
            className="rounded-md p-1 text-muted-foreground hover:bg-sidebar-accent cursor-pointer lg:hidden"
            aria-label={t('common.close')}
          >
            <X className="h-4 w-4" />
          </button>
        )}
      </div>

      <nav className="min-h-0 flex-1 space-y-1.5 overflow-y-auto px-2.5 py-3">
        {ADMIN_NAVIGATION.map((item) => {
          if (isNavGroup(item)) {
            return (
              <SidebarGroup
                key={item.id}
                group={item}
                collapsed={collapsed}
                onNavigate={onNavigate}
              />
            );
          }

          const Icon = item.icon;
          if (collapsed) {
            return (
              <Tooltip key={item.id} delayDuration={150}>
                <TooltipTrigger asChild>
                  <NavLink
                    data-xb="menu-item"
                    data-xb-collapsed={collapsed || undefined}
                    to={item.href}
                    end
                    onClick={onNavigate}
                    className={({ isActive }) =>
                      cn(
                        'mx-auto flex h-9 w-9 items-center justify-center rounded-md transition-colors',
                        isActive
                          ? 'bg-primary text-primary-foreground'
                          : 'text-sidebar-foreground/75 hover:bg-sidebar-accent hover:text-sidebar-accent-foreground',
                      )
                    }
                  >
                    <Icon className="h-4 w-4" />
                  </NavLink>
                </TooltipTrigger>
                <TooltipContent side="right">{t(item.titleKey)}</TooltipContent>
              </Tooltip>
            );
          }

          return (
            <NavLink
              data-xb="menu-item"
              data-xb-collapsed={collapsed || undefined}
              key={item.id}
              to={item.href}
              end
              onClick={onNavigate}
              className={({ isActive }) =>
                cn(
                  'flex items-center gap-2.5 rounded-md px-2.5 py-2 text-sm font-medium transition-colors',
                  isActive
                    ? 'bg-primary text-primary-foreground shadow-xs'
                    : 'text-sidebar-foreground/85 hover:bg-sidebar-accent hover:text-sidebar-accent-foreground',
                )
              }
            >
              <Icon className="h-4 w-4 shrink-0" />
              <span className="truncate">{t(item.titleKey)}</span>
            </NavLink>
          );
        })}
      </nav>

      <div className="border-t border-sidebar-border px-3 py-2.5 text-xs text-muted-foreground">
        {collapsed ? (
          <Tooltip delayDuration={150}>
            <TooltipTrigger asChild>
              <a
                href={PROJECT_GITHUB_URL}
                target="_blank"
                rel="noopener noreferrer"
                className="block truncate text-center font-mono text-[10px] transition-colors hover:text-sidebar-foreground hover:underline"
              >
                {displayVersion}
              </a>
            </TooltipTrigger>
            <TooltipContent side="right">Xboard-u {displayVersion}</TooltipContent>
          </Tooltip>
        ) : (
          <div className="flex items-center justify-center gap-1.5">
            <a
              href={PROJECT_GITHUB_URL}
              target="_blank"
              rel="noopener noreferrer"
              className="truncate font-medium transition-colors hover:text-sidebar-foreground hover:underline"
            >
              Xboard-u
            </a>
            <span className="shrink-0 font-mono text-[11px]">{displayVersion}</span>
          </div>
        )}
      </div>
    </div>
  );
}

export function Sidebar({ desktopRef }: { desktopRef: Ref<HTMLElement> }) {
  const { t } = useTranslation();
  const collapsed = useUiStore((s) => s.sidebarCollapsed);
  const mobileOpen = useUiStore((s) => s.mobileSidebarOpen);
  const setMobileOpen = useUiStore((s) => s.setMobileSidebarOpen);

  // The mobile drawer owns the plugin links while open. Give them back at the lg breakpoint.
  useEffect(() => {
    if (!mobileOpen) return;
    const desktop = window.matchMedia('(min-width: 64rem)');
    const closeOnDesktop = () => {
      if (desktop.matches) setMobileOpen(false);
    };
    closeOnDesktop();
    desktop.addEventListener('change', closeOnDesktop);
    return () => desktop.removeEventListener('change', closeOnDesktop);
  }, [mobileOpen, setMobileOpen]);

  return (
    <>
      <aside
        ref={desktopRef}
        data-xb="sidebar"
        data-xb-expanded={!collapsed}
        className={cn(
          'hidden shrink-0 border-r border-sidebar-border bg-sidebar text-sidebar-foreground transition-all duration-200 lg:block',
          collapsed && 'w-16',
        )}
      >
        <SidebarContent collapsed={collapsed} />
      </aside>

      {mobileOpen && (
        <div className="mobile-sidebar-drawer fixed inset-0 z-50 flex lg:hidden">
          <Drawer.Content
            asChild
            aria-describedby={undefined}
            onCloseAutoFocus={(event) => {
              // Ctrl/Cmd+K transfers focus directly to the search dialog.
              if (useUiStore.getState().searchOpen) event.preventDefault();
            }}
          >
            <aside data-xb="sidebar" className="relative z-10 shrink-0 border-r border-sidebar-border bg-sidebar text-sidebar-foreground shadow-xl">
              <Drawer.Title className="sr-only">{t('search.title')}</Drawer.Title>
              <SidebarContent collapsed={false} showCloseButton onNavigate={() => setMobileOpen(false)} />
            </aside>
          </Drawer.Content>
          <Drawer.Overlay className="flex-1 bg-black/50" />
        </div>
      )}
    </>
  );
}
