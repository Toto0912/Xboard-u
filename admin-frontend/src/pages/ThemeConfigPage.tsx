import { useCallback, useLayoutEffect, useRef, useState } from 'react';
import { useIsMutating, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { Palette, Settings } from 'lucide-react';
import { toast } from 'sonner';
import i18n from '@/i18n';
import {
  activateTheme,
  deleteTheme,
  getThemeConfig,
  getThemes,
  saveThemeConfig,
  uploadTheme,
  writeAppearance,
  type ThemeInfo,
  type ThemesPayload,
} from '@/api/theme';
import { ConfirmDialog } from '@/components/shared/ConfirmDialog';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { ThemeSettingsDialog } from '@/components/theme/ThemeSettingsDialog';
import {
  applyStyle, currentAppearance, forcedAppearance, isNavigating, manualReload, reloadAdminSession, reloadDocument,
} from '@/lib/appearanceRuntime';

import {
  applicationMode,
  appearancesKey,
  appearanceWriteKey as mutationKey,
  canWrite,
  InvalidAppearanceReview,
  readyAppearanceList,
  type AppearanceAction,
  type AppearanceList,
  type ThemeUpdate,
  type ThemeUpload,
} from '@/lib/appearance';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { ThemeCard, ThemeGrid, ThemeToolbar } from '@/components/theme/ThemeCards';
import { AdminAppearancePanel } from '@/components/theme/AdminAppearancePanel';
import { createThemeConfigEditor, hasUserThemeSave, matchesUserTheme } from '@/lib/themeConfig';
import { getStoredToken } from '@/lib/storage';
import { useAuthStore } from '@/stores/auth';
import { ApiError } from '@/lib/api';
import { canSend } from '@/plugins/cache';

const userUploadKey = ['admin-themes', 'upload'] as const;

interface AppearanceWrite {
  action: AppearanceAction;
  current: () => boolean;
  canReload: () => boolean;
}

function isWriteRejection(error: unknown): error is ApiError {
  return error instanceof ApiError && error.status < 500
    && (error.businessFailure || error.status >= 400);
}

// A tab may unmount during preflight. Only leaving the whole page loses the file.
function useUploadReview(current: () => boolean) {
  const [update, setUpdate] = useState<Required<ThemeUpload> | null>(null);
  const mounted = useRef(false);
  // Record the name synchronously: navigation can precede the next React commit.
  const pendingName = useRef<string | null>(null);
  const interrupted = useCallback((name: string) => {
    if (current()) toast.info(i18n.t('themePage.reviewInterrupted', { name }), { duration: 9000 });
  }, [current]);

  useLayoutEffect(() => {
    mounted.current = true;
    return () => {
      mounted.current = false;
      if (pendingName.current) interrupted(pendingName.current);
    };
  }, [interrupted]);

  function offer(file: File, review: ThemeUpdate) {
    if (!mounted.current) return interrupted(review.name);
    pendingName.current = review.name;
    setUpdate({ file, review });
  }

  const dismiss = useCallback((reason?: 'stale') => {
    if (!pendingName.current) return;
    pendingName.current = null;
    setUpdate(null);
    if (reason === 'stale' && current()) toast.error(i18n.t('appearance.reviewStale'));
  }, [current]);

  return { update, dismiss, offer };
}

function useAppearanceActions(current: () => boolean) {
  const review = useUploadReview(current);
  const { t } = useTranslation();
  const client = useQueryClient();
  const submitting = useRef(false);
  const pending = useIsMutating({ mutationKey, exact: true }) > 0;

  const mutation = useMutation({
    mutationKey,
    retry: false,
    gcTime: 0,
    networkMode: 'always',
    mutationFn: async ({ action, current }: AppearanceWrite) => {
      if (!current()) throw new Error('Session changed');
      return writeAppearance(action);
    },
    // Mutation options survive a route change. Per-call callbacks would be lost on unmount.
    onSettled: async (result, error, { action, current, canReload }) => {
      try {
        if (!current()) return;
        if (result && 'confirmation' in result) {
          if (action.kind === 'upload') review.offer(action.file, result);
          return;
        }
        if (error) {
          const rejected = isWriteRejection(error);
          if (error instanceof InvalidAppearanceReview) toast.error(t('appearance.reviewInvalid'));
          else if (rejected) toast.error(error.message);
          else toast.error(t('appearance.unknown'), { duration: 9000 });
          if (rejected && error.status !== 409) return;
        } else {
          let manual = false;
          if (result) {
            const { active: id, revision, extension } = result;
            const target = { id, revision, extension };
            // Only the submitting admin tab can safely replace this document.
            const safe = canReload() && !hasUserThemeSave() && client.isMutating() === 1;
            const mode = applicationMode(currentAppearance(), target, forcedAppearance(), safe);
            if (mode === 'reload' && current() && !forcedAppearance()) {
              // Preserve only this entry, leaving the router's state and the URL intact.
              history.replaceState({ ...history.state, xbAdminThemeTab: true }, '');
              reloadDocument();
              return;
            }
            manual = mode === 'manual' || (mode === 'apply' && !applyStyle(target, result));
          }
          const message = action.kind === 'upload'
            ? action.review ? 'themePage.updateSuccess' : 'themePage.uploadSuccess'
            : action.kind === 'settings' ? 'common.saveSuccess'
              : action.kind === 'activate' ? 'appearance.activated' : 'common.operationSuccess';
          if (manual) {
            toast.info(t('appearance.savedReload'), {
              duration: 12000,
              action: { label: t('appearance.reload'), onClick: manualReload },
            });
          } else toast.success(t(message));
        }

        const filter = { queryKey: appearancesKey, exact: true };
        await client.cancelQueries(filter);
        if (!current()) return;
        if (!error) {
          client.setQueryData<AppearanceList>(appearancesKey, (old) => old && ({
            ...old, active: result?.active ?? old.active, saved: true,
          }));
        }
        // GET failure or pause is displayed by the list. It must not turn a saved POST into a failure.
        await client.invalidateQueries(filter);
      } finally {
        submitting.current = false;
      }
    },
  });

  function submit(action: AppearanceAction, canReload: () => boolean, closeSettings?: () => void) {
    if (!current() || submitting.current || client.isMutating({ mutationKey, exact: true })) return;
    const data = readyAppearanceList(client);
    if (!data || !canWrite(data, action)) return;
    if (!canSend()) {
      toast.error(t('plugin.offline'));
      return;
    }
    submitting.current = true;
    mutation.mutate({ action, current, canReload }, {
      onSettled: (_, error) => {
        // A validation error can be corrected in place. Never resubmit an uncertain or stale write.
        if (closeSettings && (!current() || !error || !isWriteRejection(error) || error.status !== 422)) closeSettings();
      },
    });
    if (action.kind === 'upload' && action.review) review.dismiss();
  }
  return { pending, submit, current, review };
}

// The tab's identity comes from the auth store. Other tabs can change localStorage
// before this tab receives the storage event, so check both at each async boundary.
export default function ThemeConfigPage() {
  const client = useQueryClient();
  const session = useAuthStore((state) => state.token);
  const [changed, setChanged] = useState(false);
  const reloading = useRef(false);
  const mounted = useRef(false);
  const current = useCallback(() => {
    if (!session || isNavigating() || reloading.current || session !== useAuthStore.getState().token) return false;
    if (session === getStoredToken()) return true;
    if (mounted.current) {
      reloading.current = true;
      setChanged(true);
      const filter = { queryKey: appearancesKey, exact: true };
      void client.cancelQueries(filter);
      client.removeQueries(filter);
      reloadAdminSession();
    }
    return false;
  }, [client, session]);

  useLayoutEffect(() => {
    mounted.current = true;
    window.addEventListener('storage', current);
    current();
    return () => {
      mounted.current = false;
      window.removeEventListener('storage', current);
    };
  }, [current]);

  return !session || changed ? null : <ThemeConfigContent key={session} current={current} />;
}

function ThemeConfigContent({ current }: { current: () => boolean }) {
  const { t } = useTranslation();
  const queryClient = useQueryClient();
  const appearance = useAppearanceActions(current);
  const userReview = useUploadReview(current);
  const temporary = forcedAppearance();
  const [initialTab] = useState(() => temporary || history.state?.xbAdminThemeTab === true ? 'admin' : 'user');
  useLayoutEffect(() => {
    // Consume after mount, not in the initializer (StrictMode can call it twice).
    const { xbAdminThemeTab, ...state } = history.state ?? {};
    if (xbAdminThemeTab === true) history.replaceState(state, '');
  }, []);
  const uploading = useIsMutating({ mutationKey: userUploadKey, exact: true }) > 0;

  const [editor] = useState(() => createThemeConfigEditor(getThemeConfig, saveThemeConfig));
  useLayoutEffect(() => editor.close, [editor]);
  const [configTheme, setConfigTheme] = useState<{
    info: ThemeInfo;
    request: ReturnType<typeof editor.open>;
  } | null>(null);
  const [themeValues, setThemeValues] = useState<Record<string, unknown> | null>(null);
  const [savingConfig, setSavingConfig] = useState(false);
  const [deleting, setDeleting] = useState<string | null>(null);

  const themesQuery = useQuery({
    queryKey: ['admin-themes'],
    queryFn: getThemes,
    // Failed reads already show a toast. Let the reviewer retry from the toolbar.
    ...(userReview.update && { retry: false }),
    refetchOnReconnect: userReview.update ? 'always' : true,
  });

  const invalidateAll = () => {
    void queryClient.invalidateQueries({ queryKey: ['admin-themes'] });
    void queryClient.invalidateQueries({ queryKey: ['admin-config'] });
  };

  const activateMutation = useMutation({
    mutationFn: (name: string) => activateTheme(name),
    onSuccess: () => {
      toast.success(t('themePage.activated'));
      invalidateAll();
    },
  });

  const uploadMutation = useMutation({
    mutationKey: userUploadKey,
    networkMode: 'always',
    retry: false,
    gcTime: 0,
    mutationFn: ({ upload, current }: { upload: ThemeUpload; current: () => boolean }) => {
      if (!current()) throw new Error('Session changed');
      return uploadTheme(upload);
    },
    onSettled: async (review, error, { upload, current }) => {
      if (!current()) return;
      if (review) {
        userReview.offer(upload.file, review);
        return;
      }
      if (error) {
        const rejected = isWriteRejection(error);
        toast.error(rejected ? error.message : t('appearance.unknown'));
        if (rejected && error.status !== 409) return;
      } else {
        toast.success(t(upload.review ? 'themePage.updateSuccess' : 'themePage.uploadSuccess'));
      }
      await queryClient.cancelQueries({ queryKey: ['admin-themes'] });
      if (current()) invalidateAll();
    },
  });

  function submitUpload(upload: ThemeUpload) {
    if (!current() || queryClient.isMutating({ mutationKey: userUploadKey, exact: true })) return;
    if (!canSend()) {
      toast.error(t('plugin.offline'));
      return;
    }
    if (upload.review) {
      const state = queryClient.getQueryState<ThemesPayload>(['admin-themes']);
      if (state?.status !== 'success' || state.fetchStatus !== 'idle' || !state.data) return;
      if (!matchesUserTheme(state.data, upload.review)) return userReview.dismiss('stale');
    }
    uploadMutation.mutate({ upload, current });
    if (upload.review) userReview.dismiss();
  }

  const deleteMutation = useMutation({
    mutationFn: (name: string) => deleteTheme(name),
    onSuccess: () => {
      toast.success(t('common.deleteSuccess'));
      setDeleting(null);
      invalidateAll();
    },
  });

  function closeConfigDialog() {
    editor.close();
    setConfigTheme(null);
    setThemeValues(null);
    setSavingConfig(false);
  }

  async function openConfigDialog(key: string, info: ThemeInfo) {
    const request = editor.open(key, info.configs ?? []);
    setConfigTheme({ info, request });
    setThemeValues(null);
    setSavingConfig(false);
    try {
      const values = await request.load();
      if (!request.signal.aborted && current()) setThemeValues(values);
    } catch (error) {
      if (request.signal.aborted || !current()) return;
      closeConfigDialog();
      toast.error(error instanceof Error ? error.message : t('http.unknownError'));
    }
  }

  async function submitConfig() {
    if (!configTheme || !themeValues || savingConfig) return;
    if (!canSend()) return toast.error(t('plugin.offline'));
    const { request } = configTheme;
    if (!current()) return;
    const pending = request.save(themeValues);
    if (!pending) return;
    setSavingConfig(true);
    const failure = await pending.then(() => null, (error: unknown) => ({ error }));
    const target = request.saveTarget(current());
    if (target === 'ignore') return;
    if (target === 'close') return closeConfigDialog();

    if (failure) {
      const { error } = failure;
      if (target === 'background') {
        const key = isWriteRejection(error) ? 'themePage.saveRejected' : 'themePage.saveUnconfirmed';
        toast.error(t(key, { name: request.name }), { duration: 9000 });
        return;
      }
      setSavingConfig(false);
      toast.error(error instanceof Error ? error.message : t('http.unknownError'));
      return;
    }
    invalidateAll();
    if (target === 'background') return;
    toast.success(t('common.saveSuccess'));
    closeConfigDialog();
  }

  const themes = Object.entries(themesQuery.data?.themes ?? {});
  const activeName = themesQuery.data?.active;

  const userPending = activateMutation.isPending || uploading || deleteMutation.isPending;
  const userThemes = (
    <div className="space-y-5">
      <ThemeToolbar
        subtitle={t('themePage.subtitle')}
        onRefresh={() => void themesQuery.refetch()}
        refreshDisabled={themesQuery.isFetching || userPending}
        accept=".zip"
        onUpload={submitUpload}
        review={userReview}
        reviewFields={(review) => themesQuery.data && matchesUserTheme(themesQuery.data, review) ? [] : null}
        listBlocked={themesQuery.isError || themesQuery.isPaused}
        uploadDisabled={userPending || themesQuery.isFetching}
        uploading={uploading}
      />

      {themesQuery.isLoading ? (
        <ThemeGrid />
      ) : themes.length === 0 ? (
        <Card>
          <CardContent className="flex flex-col items-center justify-center gap-2 py-14 text-muted-foreground">
            <Palette className="h-8 w-8 opacity-40" />
            <p className="text-sm">{t('themePage.empty')}</p>
          </CardContent>
        </Card>
      ) : (
        <ThemeGrid>
          {themes.map(([key, theme]) => (
            <ThemeCard
              key={key}
              name={theme.name || key}
              meta={'v' + (theme.version || '1.0.0')}
              description={theme.is_system && key === 'Xboard' ? t('appearance.builtIn') : theme.description}
              builtIn={theme.is_system}
              active={activeName === key}
              disabled={userPending}
              onActivate={() => activateMutation.mutate(key)}
              onDelete={theme.can_delete ? () => setDeleting(key) : undefined}
            >
              {theme.configs && theme.configs.length > 0 && (
                <Button variant="outline" size="sm" disabled={userPending} onClick={() => void openConfigDialog(key, theme)}>
                  <Settings />{t('themePage.configure')}
                </Button>
              )}
            </ThemeCard>
          ))}
        </ThemeGrid>
      )}
    </div>
  );

  return (
    <div className="space-y-6">
      <h1 className="text-2xl font-semibold tracking-tight">{t('nav.themeConfig')}</h1>
      {temporary && (
        <p role="status" className="rounded-md border border-border bg-muted p-3 text-sm">{t('appearance.temporary')}</p>
      )}
      <Tabs defaultValue={initialTab} className="space-y-5" onValueChange={(value) => {
        if (value === 'user' && userReview.update) void themesQuery.refetch({ cancelRefetch: false });
      }}>
        <TabsList className="h-auto max-w-full">
          <TabsTrigger value="user" className="min-w-0 whitespace-normal">{t('appearance.userTab')}</TabsTrigger>
          <TabsTrigger value="admin" className="min-w-0 whitespace-normal">{t('appearance.adminTab')}</TabsTrigger>
        </TabsList>
        <TabsContent value="user">{userThemes}</TabsContent>
        <TabsContent value="admin">
          <AdminAppearancePanel
            {...appearance}
            temporary={temporary}
            busyElsewhere={!!(userReview.update || configTheme || deleting || userPending)}
          />
        </TabsContent>
      </Tabs>

      {configTheme && (
        <ThemeSettingsDialog
          name={configTheme.info.name || configTheme.request.name}
          description={t('themePage.configDesc')}
          fields={configTheme.info.configs ?? []}
          values={themeValues}
          saving={savingConfig}
          onChange={(key, value) => setThemeValues((prev) => ({ ...prev, [key]: value }))}
          onSave={() => void submitConfig()}
          onClose={closeConfigDialog}
        />
      )}

      <ConfirmDialog
        open={Boolean(deleting)}
        onOpenChange={(open) => !open && setDeleting(null)}
        title={t('themePage.deleteTitle')}
        description={t('themePage.deleteDesc', { name: deleting ?? '' })}
        loading={deleteMutation.isPending}
        onConfirm={() => deleting && deleteMutation.mutate(deleting)}
      />
    </div>
  );
}
