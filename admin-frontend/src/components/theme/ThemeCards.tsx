import { useEffect, useRef, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Check, Loader2, RotateCcw, Trash2, Upload } from 'lucide-react';
import { ConfirmDialog } from '@/components/shared/ConfirmDialog';
import type { TFunction } from 'i18next';
import { hasMotionCss, hasScript, type Extension, type ThemeUpdate, type ThemeUpload } from '@/lib/appearance';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { Card, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';

export function extensionWarning(t: TFunction, from: Extension | undefined, to: Extension, active: boolean | 'return') {
  const previous = from && hasScript(from);
  return [
    active && from && !previous && hasScript(to) && t('appearance.addScript'),
    previous && !hasScript(to) && t('appearance.removeScript'),
    from === 'css' && to === 'none' && t('appearance.removeCss'),
    hasScript(to) && t('appearance.scriptRisk'),
    hasMotionCss(to) && t('appearance.cssRisk'),
    to !== 'none' && active !== 'return' && t(active ? 'appearance.trustSource' : 'appearance.notRunning'),
  ].filter(Boolean).join(' ');
}

export interface ThemeReview {
  update: Required<ThemeUpload> | null;
  dismiss: (reason?: 'stale') => void;
}

interface ThemeToolbarProps {
  subtitle: string;
  onRefresh?: () => void;
  refreshDisabled: boolean;
  accept: string;
  onUpload: (upload: ThemeUpload) => void;
  review: ThemeReview;
  reviewFields: (review: ThemeUpdate) => string[] | null | undefined;
  listBlocked: boolean;
  uploadDisabled: boolean;
  uploading: boolean;
  children?: ReactNode;
}

export function ThemeToolbar({
  subtitle, onRefresh, refreshDisabled, onUpload, review: { update, dismiss }, reviewFields,
  listBlocked, uploadDisabled, uploading, accept, children,
}: ThemeToolbarProps) {
  const { t } = useTranslation();
  const input = useRef<HTMLInputElement>(null);
  const labels = update && !uploadDisabled && !listBlocked ? reviewFields(update.review) : undefined;
  const stale = labels === null;
  const review = update?.review;
  const from = review?.from_extension;
  const to = review?.to_extension;
  useEffect(() => {
    if (stale) dismiss('stale');
  }, [stale, dismiss]);
  return (
    <div className="flex flex-wrap items-start justify-between gap-3">
      <div className="min-w-0 flex-1 basis-72 space-y-1">
        <p className="text-sm text-muted-foreground sm:flex sm:min-h-9 sm:items-center">{subtitle}</p>
        {children}
      </div>
      <div className="flex flex-wrap gap-2">
        {onRefresh && (
          <Button variant="outline" onClick={onRefresh} disabled={refreshDisabled}>
            <RotateCcw />{t('common.refresh')}
          </Button>
        )}
        <input ref={input} type="file" accept={accept} className="hidden" disabled={uploadDisabled || !!update}
          onChange={(event) => {
            const file = event.currentTarget.files?.[0];
            event.currentTarget.value = '';
            if (file && !uploadDisabled && !update) onUpload({ file });
          }} />
        <Button onClick={() => input.current?.click()} disabled={uploadDisabled || !!update}>
          {uploading ? <Loader2 className="animate-spin" /> : <Upload />}
          {t('themePage.upload')}
        </Button>
      </div>
      {update && listBlocked && (
        <div className="flex w-full flex-wrap items-center gap-2">
          <p role="status" className="min-w-0 flex-1 wrap-anywhere text-sm">
            {t('themePage.reviewPending', { name: update.review.name })}
          </p>
          <Button variant="outline" size="sm" onClick={() => dismiss()}>{t('common.cancel')}</Button>
        </div>
      )}
      {update && labels && (
        <ConfirmDialog
          open
          onOpenChange={(open) => !open && dismiss()}
          title={t('themePage.updateTitle', {
            name: update.review.name === update.review.id
              ? update.review.name : update.review.name + ' (' + update.review.id + ')',
          })}
          description={[
            t(!update.review.active ? 'themePage.updateInactive' : to ? 'appearance.updateActive' : 'themePage.updateActive', {
              from: update.review.from, to: update.review.to,
            }),
            from && to && (from !== 'none' || to !== 'none') &&
              [t('appearance.type.' + from), t('appearance.type.' + to)].join(' → '),
            labels.length > 0 && t('appearance.resetNotice', {
              fields: labels.join(t('appearance.separator')),
            }),
          ].filter(Boolean).join('\n\n')}
          warning={from && to ? extensionWarning(t, from, to, update.review.active) : undefined}
          confirmLabel={t(to && to !== 'none' ? 'appearance.trustUpdate' : 'themePage.confirmUpdate')}
          destructive={false}
          onConfirm={() => onUpload(update)}
        />
      )}
    </div>
  );
}

export function ThemeGrid({ children }: { children?: ReactNode }) {
  return (
    <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3" aria-busy={children == null}>
      {children ?? <><Skeleton className="h-44" /><Skeleton className="h-44" /></>}
    </div>
  );
}

interface ThemeCardProps {
  name: string;
  meta: string;
  description?: string;
  builtIn: boolean;
  active: boolean;
  activeLabel?: string;
  extension?: Extension;
  disabled: boolean;
  onActivate: () => void;
  onDelete?: () => void;
  children?: ReactNode;
}

export function ThemeCard({
  name, meta, description, builtIn, active, activeLabel, extension, disabled, onActivate, onDelete, children,
}: ThemeCardProps) {
  const { t } = useTranslation();
  return (
    <Card className="flex flex-col">
      <CardHeader className="flex-1 space-y-2">
        <div className="space-y-1">
          <div className="flex flex-wrap items-start justify-between gap-2">
            <CardTitle className="min-w-0 wrap-anywhere text-base">{name}</CardTitle>
            <div className="ml-auto flex flex-wrap items-center justify-end gap-1.5">
              <Badge variant="outline">{t(builtIn ? 'themePage.system' : 'themePage.custom')}</Badge>
              {extension && hasScript(extension) && <Badge variant="outline">{t('appearance.type.js')}</Badge>}
              {extension && hasMotionCss(extension) && <Badge variant="outline">{t('appearance.type.css')}</Badge>}
              {active && (
                <Badge variant="success" className="gap-1 bg-emerald-50 text-emerald-800 dark:bg-[#0d382e]">
                  <Check size={12} />{activeLabel ?? t('themePage.active')}
                </Badge>
              )}
            </div>
          </div>
          <p className="wrap-anywhere text-xs text-muted-foreground">{meta}</p>
        </div>
        <CardDescription className="wrap-anywhere text-pretty">{description || '—'}</CardDescription>
      </CardHeader>
      {(!active || children) && (
        <CardFooter className="flex-wrap gap-2 border-t py-3">
          {!active && (
            <Button size="sm" disabled={disabled} onClick={onActivate}>
              {t('themePage.activate')}
            </Button>
          )}
          {children}
          {!active && onDelete && (
            <Button danger variant="ghost" size="icon" disabled={disabled} onClick={onDelete}
              aria-label={t('common.delete')} title={t('common.delete')}
              className="ml-auto h-8 w-8 text-destructive hover:text-destructive">
              <Trash2 />
            </Button>
          )}
        </CardFooter>
      )}
    </Card>
  );
}
