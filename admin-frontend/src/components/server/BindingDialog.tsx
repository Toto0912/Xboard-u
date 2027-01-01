import { useLayoutEffect, useRef, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { useQueryClient } from '@tanstack/react-query';
import { Loader2 } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { ApiError } from '@/lib/api';
import { getStoredToken } from '@/lib/storage';
import { refreshNodeLists } from '@/lib/serverQueries';
import { changesBinding, waitForMigration, type BindingGuard } from '@/lib/nodeBinding';
import { requestMigration } from '@/api/serverNode';

interface Props {
  title: string;
  description: string;
  confirmLabel: string;
  guard: BindingGuard;
  target: number | null;
  disabled?: boolean;
  saving?: boolean;
  onCancel: () => void;
  onSubmit: (guard: BindingGuard) => void;
  children?: (busy: boolean) => ReactNode;
}

export function BindingDialog({
  title, description, confirmLabel, guard, target, disabled, saving, onCancel, onSubmit, children,
}: Props) {
  const { t } = useTranslation();
  const client = useQueryClient();
  const active = useRef<AbortController | null>(null);
  const [waiting, setWaiting] = useState(false);
  const [failed, setFailed] = useState<number[]>([]);
  const sources = guard.original_bindings;
  const affected = Object.keys(sources).map(Number).filter((id) => changesBinding(sources[id], target));
  const snapshot = JSON.stringify([guard, target, disabled]);

  useLayoutEffect(() => {
    setWaiting(false);
    setFailed([]);
    return () => {
      active.current?.abort();
      active.current = null;
    };
  }, [snapshot]);

  const close = () => {
    if (saving) return;
    active.current?.abort();
    onCancel();
  };

  const confirm = async (skip = false) => {
    if (disabled || saving || active.current || (skip && !failed.length)) return;
    if (!navigator.onLine) {
      toast.error(t('serverNode.migrationOffline'));
      return;
    }
    if (!affected.length || skip) {
      setFailed([]);
      onSubmit(skip ? { ...guard, migration_id: 'unconfirmed' } : guard);
      return;
    }
    const token = getStoredToken();
    const controller = new AbortController();
    active.current = controller;
    setWaiting(true);
    setFailed([]);
    const current = () => !controller.signal.aborted && token === getStoredToken();
    try {
      const result = await waitForMigration(affected, controller.signal,
        (id, signal) => requestMigration(guard, target, id, signal));
      if (!current()) return;
      if (result.id && navigator.onLine) onSubmit({ ...guard, migration_id: result.id });
      else setFailed(result.missing.length ? result.missing : affected);
    } catch (error) {
      if (!current()) return;
      if (error instanceof ApiError && [401, 403, 409, 422].includes(error.status)) {
        if (error.status === 409) {
          toast.error(error.message || t('serverNode.bindingChanged'));
          void refreshNodeLists(client, 'bindings');
        } else if (error.status !== 401) toast.error(error.message);
        onCancel();
      } else {
        setFailed(affected);
      }
    } finally {
      if (active.current === controller) {
        active.current = null;
        setWaiting(false);
      }
    }
  };

  const busy = waiting || !!saving;
  const warning = failed.length > 0;
  return (
    <Dialog open onOpenChange={(open) => { if (!open) close(); }}>
      <DialogContent data-xb-no-motion="" className="max-h-[85vh] max-w-md grid-cols-1 overflow-y-auto">
        <DialogHeader>
          <DialogTitle className="wrap-anywhere pr-5">{title}</DialogTitle>
          <DialogDescription className="wrap-anywhere">{description}</DialogDescription>
        </DialogHeader>
        {children?.(busy)}
        {affected.length > 0 && !saving && (
          <div role="status" className="space-y-1 text-sm">
            {warning ? (
              <>
                <strong>{t('serverNode.migrationFailed', { count: failed.length })}</strong>
                <p className="max-h-24 overflow-y-auto wrap-anywhere text-muted-foreground">
                  {failed.map((id) => '#' + id).join(', ')}
                </p>
              </>
            ) : (
              <span className="text-muted-foreground">
                {t(waiting ? 'serverNode.migrationWaiting' : 'serverNode.bindingRisk')}
              </span>
            )}
          </div>
        )}
        <div className="flex flex-wrap justify-end gap-2">
          <Button type="button" variant="outline" disabled={saving} onClick={close}>{t('common.cancel')}</Button>
          {/* Keep the original click target safe if an offline node fails immediately. */}
          {warning && (
            <Button type="button" danger variant="destructive" disabled={busy || disabled}
              onClick={() => void confirm(true)}>
              {t(target ? 'serverNode.continueMigration' : 'serverNode.continueUnbind')}
            </Button>
          )}
          <Button type="button" disabled={busy || disabled} onClick={() => void confirm()}>
            {busy && <Loader2 className="h-4 w-4 animate-spin" />}
            {warning ? t('serverNode.migrationRetry') : confirmLabel}
          </Button>
        </div>
      </DialogContent>
    </Dialog>
  );
}
