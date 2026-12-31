import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useMutationState, useQuery, useQueryClient } from '@tanstack/react-query';
import { Copy, RotateCcw, Settings, Trash2 } from 'lucide-react';
import { toast } from 'sonner';
import { currentAppearance, manualReload, recoveryAddress, reloadDocument } from '@/lib/appearanceRuntime';
import { getAppearances } from '@/api/theme';
import {
  InvalidAppearanceData, appearanceFields, appearancesKey, appearanceWriteKey, canWrite, currentReviewFields, formSettings, hasBackground, isZip, validBackground,
  sameAppearance, type AppearanceAction, type AppearanceCard, type ThemeUpload,
} from '@/lib/appearance';
import { ConfirmDialog } from '@/components/shared/ConfirmDialog';
import { extensionWarning, ThemeCard, ThemeGrid, ThemeToolbar, type ThemeReview } from '@/components/theme/ThemeCards';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { ApiError } from '@/lib/api';
import { ThemeSettingsDialog } from '@/components/theme/ThemeSettingsDialog';

function RecoveryLink() {
  const { t } = useTranslation();
  const [fallback, setFallback] = useState('');
  async function copyLink() {
    const url = recoveryAddress();
    try {
      await navigator.clipboard.writeText(url);
      toast.success(t('appearance.copied'));
    } catch {
      setFallback(url);
    }
  }
  return (
    <div data-xb-recovery="true" className="space-y-2 text-foreground">
      <Button data-xb-protected="true" variant="link" className="h-auto max-w-full whitespace-normal rounded-md bg-card px-2 py-1 text-xs" onClick={() => void copyLink()}>
        <Copy />{t('appearance.recovery')}
      </Button>
      {fallback && <input readOnly value={fallback} aria-label={t('appearance.recovery')}
        className="block w-full rounded border bg-card p-2 text-xs" onFocus={(e) => e.currentTarget.select()} />}
    </div>
  );
}

interface Props {
  pending: boolean;
  current: () => boolean;
  submit: (action: AppearanceAction, canReload: () => boolean, closeSettings?: () => void) => void;
  review: ThemeReview;
  temporary: boolean;
  busyElsewhere: boolean;
}

export function AdminAppearancePanel({ pending, submit: start, current, review, temporary, busyElsewhere }: Props) {
  const { t } = useTranslation();
  const client = useQueryClient();
  const [editor, setEditor] = useState<{
    action: Extract<AppearanceAction, { kind: 'settings' }>;
    invalid?: boolean;
  } | null>(null);
  const [confirmation, setConfirmation] = useState<Extract<AppearanceAction, { kind: 'delete' | 'activate' }> | null>(null);
  const [returnTo, setReturnTo] = useState<AppearanceCard | null>(null);
  // Radix unmounts this panel on a tab change. A new instance cannot unlock an old callback.
  const reloadAllowed = useRef(false);
  useLayoutEffect(() => {
    reloadAllowed.current = !busyElsewhere && !review.update && !editor && !confirmation && !returnTo;
    return () => { reloadAllowed.current = false; };
  });
  function submit(action: AppearanceAction, closeSettings?: () => void) {
    start(action, () => reloadAllowed.current && window.location.hash.split('?')[0] === '#/config/theme', closeSettings);
  }

  const [uploading] = useMutationState({
    filters: { mutationKey: appearanceWriteKey, exact: true, status: 'pending' },
    select: (mutation) => {
      const action = (mutation.state.variables as { action: AppearanceAction }).action;
      return action.kind === 'upload' ? action.file.name : null;
    },
  });
  const query = useQuery({
    queryKey: appearancesKey,
    queryFn: ({ signal }) => getAppearances(signal, current),
    // Option order is part of the author’s declaration, even if every key and label is unchanged.
    structuralSharing: false,
    retry: false,
    staleTime: 0,
  });
  const { data } = query;
  const blocked = query.isError || query.isPaused;
  const ready = query.isSuccess && query.fetchStatus === 'idle'
    && !client.getQueryState(appearancesKey)?.isInvalidated && !data?.saved;
  const disabled = pending || !ready;
  const acceptsZip = data?.zipStorage === 'ready';
  const issue = query.isPaused
    ? t(data?.saved ? 'appearance.savedOffline' : 'appearance.offline')
    : data?.saved ? t('appearance.savedError')
      : query.error instanceof ApiError ? query.error.message
        : query.error instanceof InvalidAppearanceData ? t('appearance.invalidList')
        : t(query.error?.name === 'TimeoutError' ? 'appearance.readTimeout' : 'appearance.readError');

  const valid = !!confirmation && !!data && !disabled && canWrite(data, confirmation);
  useEffect(() => {
    if (confirmation && !valid) setConfirmation(null);
  }, [confirmation, valid]);
  const enabling = confirmation?.kind === 'activate' ? confirmation.target : null;
  const site = data?.themes.find((theme) => theme.id === data.active);
  const differs = site && !sameAppearance(currentAppearance(), {
    id: site.id, revision: site.revision ?? null, extension: site.extension,
  });
  const canExit = temporary && !!site && !disabled && !review.update && !busyElsewhere;
  const validExit = canExit && site.expected === returnTo?.expected && site.id === returnTo.id;
  useEffect(() => {
    if (returnTo && !validExit) setReturnTo(null);
  }, [returnTo, validExit]);

  function exitTemporary() {
    if (!canExit || !current()) return;
    if (site.extension !== 'none' && !validExit) setReturnTo(site);
    else reloadDocument('exit-default');
  }
  const deleting = confirmation?.kind === 'delete' ? confirmation.target : null;
  const damaged = deleting?.kind === 'damaged';

  useEffect(() => {
    if (editor && !pending && ready && data && !canWrite(data, editor.action)) {
      setEditor(null);
      toast.error(t('appearance.settingsChanged'));
    }
  }, [editor, pending, ready, data, t]);

  function configure(target: AppearanceCard) {
    if (!current() || disabled || !data) return;
    const settings = formSettings(target, target.settings);
    setEditor({ action: { kind: 'settings', target, active: data.active === target.id, settings } });
  }

  function saveSettings() {
    if (!editor || pending || !current()) return;
    if (!ready || !data || !canWrite(data, editor.action)) {
      setEditor(null);
      toast.error(t('appearance.settingsChanged'));
      return;
    }
    const { target } = editor.action;
    const settings = formSettings(target, editor.action.settings);
    if (hasBackground(target) && !validBackground(settings.background_url)) {
      setEditor({ ...editor, invalid: true });
      return;
    }
    submit({ ...editor.action, settings }, () => setEditor(null));
  }

  function change(key: string, value: string | boolean) {
    if (!editor || pending) return;
    const { action } = editor;
    const { settings } = action;
    const next = key === 'theme_color' || key === 'background_url'
      ? { ...settings, [key]: value }
      : { ...settings, custom: { ...settings.custom, [key]: value } };
    setEditor({ action: { ...action, settings: next }, invalid: key !== 'background_url' && editor.invalid });
  }

  function choose(upload: ThemeUpload) {
    if (disabled || !data) return;
    const { file } = upload;
    const action = { kind: 'upload', ...upload } as const;
    if (!canWrite(data, action)) {
      if (upload.review) {
        toast.error(t('themePage.stale'));
        void query.refetch();
      } else {
        toast.error(t(acceptsZip ? 'appearance.format' : 'appearance.jsonOnly'));
      }
    } else if (file.size > (isZip(file) ? 4194304 : 16384)) {
      toast.error(t(isZip(file) ? 'appearance.zipLimit' : 'appearance.jsonLimit'));
    } else {
      submit(action);
    }
  }

  return (
    <div className="space-y-5">
      <ThemeToolbar
        subtitle={t('appearance.subtitle')}
        onRefresh={blocked ? undefined : () => void query.refetch()}
        refreshDisabled={pending || query.isFetching}
        accept={acceptsZip ? '.json,.zip' : '.json'}
        onUpload={choose}
        review={review}
        reviewFields={(update) => currentReviewFields(client, update, t)}
        listBlocked={blocked}
        uploadDisabled={disabled}
        uploading={!!uploading}
      >
        <RecoveryLink />
      </ThemeToolbar>
      {uploading && <p role="status" className="break-all text-sm">{t('appearance.uploading', { file: uploading })}</p>}
      {blocked ? (
        <Card data-xb-protected="true">
          <CardContent className="flex flex-wrap items-center justify-between gap-3 p-5">
            <p role="alert" className="text-sm text-destructive">{issue}</p>
            <Button variant="outline" size="sm" onClick={() => void query.refetch()} disabled={query.isFetching}>
              <RotateCcw />{t('common.refresh')}
            </Button>
          </CardContent>
        </Card>
      ) : !ready || !data ? (
        <ThemeGrid />
      ) : (
        <>
          {temporary && site && (
            <Button variant="outline" disabled={!canExit} onClick={exitTemporary}>{t('appearance.exitTemporary')}</Button>
          )}
          {!temporary && differs && (
            <div role="status" className="flex flex-wrap items-center gap-3 text-sm text-muted-foreground">
              {t('appearance.different')}
              <Button size="sm" variant="outline" disabled={disabled} onClick={manualReload}>{t('appearance.reload')}</Button>
            </div>
          )}
          {!acceptsZip && (
            <p role="status" className="rounded-md border bg-muted p-3 text-sm">
              {t('appearance.' + data.zipStorage)}
            </p>
          )}
          {data.active === null && <p role="alert" className="text-sm text-destructive">{t('appearance.missing')}</p>}
          {data.invalid.map((id) => {
            const item = data.invalidPackages.find((entry) => entry.id === id);
            const action = item && { kind: 'delete', target: item } as const;
            return (
              <div key={id} role="alert" className="flex flex-wrap items-center justify-between gap-2 rounded-md border border-destructive/40 p-3">
                <p className="break-all text-sm text-destructive">{t('appearance.invalid', { ids: id })}</p>
                {action && canWrite(data, action) && (
                  <Button danger size="sm" variant="outline" disabled={disabled} className="text-destructive"
                    onClick={() => setConfirmation(action)}><Trash2 />{t('appearance.deleteDamaged')}</Button>
                )}
              </div>
            );
          })}
          <ThemeGrid>
            {data.themes.map((theme) => {
              const builtIn = theme.kind === 'builtin';
              const active = theme.id === data.active;
              const meta = builtIn ? 'v' + theme.version
                : [theme.version && 'v' + theme.version, theme.kind.toUpperCase(), theme.id, theme.author].filter(Boolean).join(' · ');
              const remove = { kind: 'delete', target: theme } as const;
              return (
                <ThemeCard
                  key={theme.id}
                  name={theme.name || (builtIn ? 'Xboard' : theme.id)}
                  meta={meta}
                  description={builtIn ? t('appearance.builtIn') : theme.description}
                  builtIn={builtIn}
                  active={active}
                  activeLabel={temporary && !builtIn ? t('appearance.inUse') : undefined}
                  disabled={disabled}
                  extension={theme.extension}
                  onActivate={() => {
                    const activate = { kind: 'activate', target: theme } as const;
                    if (theme.extension === 'none') submit(activate);
                    else setConfirmation(activate);
                  }}
                  onDelete={canWrite(data, remove) ? () => setConfirmation(remove) : undefined}
                >
                  <Button variant="outline" size="sm" disabled={disabled} onClick={() => configure(theme)}>
                    <Settings />{t('themePage.configure')}
                  </Button>
                </ThemeCard>
              );
            })}
          </ThemeGrid>
        </>
      )}
      {editor && (
        <ThemeSettingsDialog
          name={editor.action.target.name || editor.action.target.id}
          description={t(hasBackground(editor.action.target) ? 'appearance.configDesc' : 'appearance.customDesc')}
          fields={appearanceFields(editor.action.target, t)}
          values={{ ...editor.action.settings.custom, theme_color: editor.action.settings.theme_color,
            background_url: editor.action.settings.background_url }}
          saving={pending || !ready}
          error={editor.invalid ? { field: 'background_url', message: t('appearance.invalidUrl') } : undefined}
          onChange={change}
          onToggle={change}
          onSave={saveSettings}
          onClose={() => setEditor(null)}
        />
      )}
      {validExit && (
        <ConfirmDialog
          open
          title={t('appearance.exitTemporary')}
          description={t('appearance.returnTo', { name: site.name, version: site.version })}
          warning={extensionWarning(t, undefined, site.extension, 'return')}
          confirmLabel={t('appearance.exitConfirm')}
          destructive={false}
          onOpenChange={(open) => !open && setReturnTo(null)}
          onConfirm={exitTemporary}
        />
      )}
      <ConfirmDialog
        open={valid}
        onOpenChange={(open) => !open && setConfirmation(null)}
        title={enabling ? t('appearance.trustTitle', { name: enabling.name, version: enabling.version })
          : t(damaged ? 'appearance.deleteDamaged' : 'themePage.deleteTitle')}
        description={enabling ? t('appearance.type.' + enabling.extension)
          : t(damaged ? 'appearance.damagedConfirm' : 'appearance.deleteConfirm', { id: deleting?.id })}
        warning={enabling ? extensionWarning(t, site?.extension, enabling.extension, true) : undefined}
        destructive={!enabling}
        confirmLabel={enabling ? t('appearance.trustActivate') : undefined}
        loading={disabled}
        onConfirm={() => {
          if (valid && confirmation) submit(confirmation);
        }}
      />
    </div>
  );
}
