import { lazy, Suspense, useEffect, type ReactNode } from 'react';
import { createHashRouter, useLocation, useOutletContext } from 'react-router-dom';
import { usePluginNavigation } from '@/plugins/PluginNavigation';
import { leaveAdmin } from '@/lib/appearanceRuntime';
import { AdminLayout } from '@/components/layout/AdminLayout';
import { AuthGuard } from '@/components/layout/AuthGuard';
import { FLAT_NAV_ITEMS } from '@/config/navigation';

const SignInPage = lazy(() => import('@/pages/SignInPage'));
const DashboardPage = lazy(() => import('@/pages/DashboardPage'));
const SystemConfigPage = lazy(() => import('@/pages/SystemConfigPage'));
const PaymentConfigPage = lazy(() => import('@/pages/PaymentConfigPage'));
const PluginPage = lazy(() => import('@/pages/PluginPage'));
const PluginManagementPage = lazy(() => import('@/pages/PluginManagementPage'));
const ThemeConfigPage = lazy(() => import('@/pages/ThemeConfigPage'));
const ServerGroupPage = lazy(() => import('@/pages/ServerGroupPage'));
const ServerRoutePage = lazy(() => import('@/pages/ServerRoutePage'));
const ServerMachinePage = lazy(() => import('@/pages/ServerMachinePage'));
const ServerManagePage = lazy(() => import('@/pages/ServerManagePage'));
const PlanManagePage = lazy(() => import('@/pages/PlanManagePage'));
const OrderManagePage = lazy(() => import('@/pages/OrderManagePage'));
const CouponManagePage = lazy(() => import('@/pages/CouponManagePage'));
const GiftCardManagePage = lazy(() => import('@/pages/GiftCardManagePage'));
const UserManagePage = lazy(() => import('@/pages/UserManagePage'));
const TrafficResetLogsPage = lazy(() => import('@/pages/TrafficResetLogsPage'));
const NoticeManagePage = lazy(() => import('@/pages/NoticeManagePage'));
const KnowledgeManagePage = lazy(() => import('@/pages/KnowledgeManagePage'));
const TicketManagePage = lazy(() => import('@/pages/TicketManagePage'));
const ErrorPage = lazy(() => import('@/pages/ErrorPage'));

function LazyFallback() {
  return (
    <div className="flex h-48 items-center justify-center text-sm text-muted-foreground">
      Loading...
    </div>
  );
}

function withSuspense(node: ReactNode) {
  return <Suspense fallback={<LazyFallback />}>{node}</Suspense>;
}

function PageReady() {
  const { pathname } = useLocation();
  const ready = useOutletContext<(path: string, valid: boolean) => void>();
  const { current, loading, failed } = usePluginNavigation();
  const plugin = pathname.startsWith('/plugins/');
  const valid = !plugin || (!failed && !current.error && !!(current.page || current.menu));

  useEffect(() => {
    if (!plugin || !loading) ready(pathname, valid);
  }, [pathname, ready, plugin, loading, valid]);
  return null;
}

function protectedPage(node: ReactNode) {
  return withSuspense(<>{node}<PageReady /></>);
}

const pages = {
  '/': <DashboardPage />,
  '/config/system': <SystemConfigPage />,
  '/config/payment': <PaymentConfigPage />,
  '/config/plugin': <PluginManagementPage />,
  '/config/theme': <ThemeConfigPage />,
  '/server/group': <ServerGroupPage />,
  '/server/route': <ServerRoutePage />,
  '/server/machine': <ServerMachinePage />,
  '/server/manage': <ServerManagePage />,
  '/finance/plan': <PlanManagePage />,
  '/finance/order': <OrderManagePage />,
  '/finance/coupon': <CouponManagePage />,
  '/finance/gift-card': <GiftCardManagePage />,
  '/user/manage': <UserManagePage />,
  '/user/traffic-reset-logs': <TrafficResetLogsPage />,
  '/config/notice': <NoticeManagePage />,
  '/config/knowledge': <KnowledgeManagePage />,
  '/user/ticket': <TicketManagePage />,
};

export type AdminHref = keyof typeof pages;

const protectedChildren = FLAT_NAV_ITEMS.map((item) => {
  const page = pages[item.href] ?? <ErrorPage code="404" />;
  if (item.href === '/') {
    return {
      index: true,
      element: protectedPage(page),
    };
  }
  return {
    path: item.href.replace(/^\//, ''),
    element: protectedPage(page),
  };
});

function watchPath(visit: (path: string) => void): () => void {
  return router.subscribe(({ location }) => visit(location.pathname));
}

export const router = createHashRouter([
  {
    path: '/sign-in',
    element: withSuspense(<SignInPage />),
  },
  {
    path: '/404',
    element: withSuspense(<ErrorPage code="404" />),
  },
  {
    path: '/500',
    element: withSuspense(<ErrorPage code="500" />),
  },
  {
    path: '/503',
    element: withSuspense(<ErrorPage code="503" />),
  },
  {
    id: 'admin',
    path: '/',
    element: (
      <AuthGuard>
        <AdminLayout watchPath={watchPath} />
      </AuthGuard>
    ),
    children: [
      ...protectedChildren,
      { path: 'plugins/:pluginCode/*', caseSensitive: true, element: protectedPage(<PluginPage />) },
    ],
  },
  {
    path: '*',
    element: withSuspense(<ErrorPage code="404" />),
  },
]);

// A public hash can be reached directly or via history, independently of a logout.
router.subscribe(({ matches }) => {
  if (!matches.some(({ route }) => route.id === 'admin')) leaveAdmin();
});
