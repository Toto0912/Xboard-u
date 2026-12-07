import { BookOpen, Copy, ExternalLink, QrCode } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router-dom';
import { toast } from 'sonner';
import { QrCodeBox } from '@/components/shared/QrCodeBox';
import { Button } from '@/components/ui/button';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { copyToClipboard } from '@/lib/format';
import { getLoonImportUrl, isValidSubscribeUrl } from '@/lib/loonImport';
import { getUserSettings } from '@/lib/settings';

interface OneClickSubscribeDialogProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  subscribeUrl: string;
}

type DialogView = 'main' | 'qr' | 'loon';

function encodeBase64Utf8(str: string): string {
  try {
    const bytes = new TextEncoder().encode(str);
    let bin = '';
    for (const b of bytes) bin += String.fromCharCode(b);
    return btoa(bin);
  } catch {
    return btoa(str);
  }
}

export function OneClickSubscribeDialog({
  open,
  onOpenChange,
  subscribeUrl,
}: OneClickSubscribeDialogProps) {
  const { t } = useTranslation();
  const navigate = useNavigate();
  const { title } = getUserSettings();
  const [view, setView] = useState<DialogView>('main');
  const prevViewRef = useRef<DialogView>('main');
  const loonTriggerRef = useRef<HTMLButtonElement>(null);
  const loonHeadingRef = useRef<HTMLHeadingElement>(null);

  const encodedUrl = encodeURIComponent(subscribeUrl);
  const encodedTitle = encodeURIComponent(title);

  const validUrl = isValidSubscribeUrl(subscribeUrl);
  const activeView: DialogView = validUrl ? view : 'main';
  const loonProfileHref = getLoonImportUrl(subscribeUrl, 'profile');
  const loonNodesHref = getLoonImportUrl(subscribeUrl, 'nodes');

  useEffect(() => {
    if (!open || !validUrl) {
      setView('main');
    }
  }, [open, validUrl]);

  useEffect(() => {
    const prev = prevViewRef.current;
    prevViewRef.current = activeView;
    if (!open) return;

    if (prev !== 'loon' && activeView === 'loon') {
      const id = requestAnimationFrame(() => loonHeadingRef.current?.focus());
      return () => cancelAnimationFrame(id);
    }
    if (prev === 'loon' && activeView === 'main') {
      const id = requestAnimationFrame(() => loonTriggerRef.current?.focus());
      return () => cancelAnimationFrame(id);
    }
  }, [activeView, open]);

  const clients = [
    {
      name: 'Clash / Mihomo',
      href: `clash://install-config?url=${encodedUrl}&name=${encodedTitle}`,
    },
    {
      name: 'Hiddify',
      href: `hiddify://import/${encodedUrl}#${encodedTitle}`,
    },
    {
      name: 'Shadowrocket',
      href: `shadowrocket://add/sub://${encodeBase64Utf8(subscribeUrl)}?remark=${encodedTitle}`,
    },
    {
      name: 'sing-box',
      href: `sing-box://import-remote-profile?url=${encodedUrl}#${encodedTitle}`,
    },
    {
      name: 'Stash',
      href: `stash://install-config?url=${encodedUrl}&name=${encodedTitle}`,
    },
    {
      name: 'Surge',
      href: `surge:///install-config?url=${encodedUrl}&name=${encodedTitle}`,
    },
    {
      name: 'Surfboard',
      href: `surfboard:///install-config?url=${encodedUrl}&name=${encodedTitle}`,
    },
  ];

  const handleCopy = async () => {
    if (!subscribeUrl) return;
    const ok = await copyToClipboard(subscribeUrl);
    if (ok) toast.success(t('common.copied'));
    else toast.error(t('common.copyFailed'));
  };

  return (
    <Dialog
      open={open}
      onOpenChange={(next) => {
        if (!next) setView('main');
        onOpenChange(next);
      }}
    >
      <DialogContent className="max-w-md max-h-[85vh] overflow-y-auto">
        <DialogHeader>
          <DialogTitle
            ref={activeView === 'loon' ? loonHeadingRef : undefined}
            tabIndex={activeView === 'loon' ? -1 : undefined}
            className={activeView === 'loon' ? 'focus:outline-none' : undefined}
          >
            {activeView === 'loon'
              ? t('dashboard.loonImportTitle')
              : t('dashboard.subscribeModalTitle')}
          </DialogTitle>
          <DialogDescription>
            {activeView === 'qr'
              ? t('dashboard.qrModalDesc')
              : activeView === 'loon'
                ? t('dashboard.loonImportDesc')
                : t('dashboard.subscribeModalDesc')}
          </DialogDescription>
        </DialogHeader>

        {activeView === 'qr' && validUrl ? (
          <div className="flex flex-col items-center gap-4 py-2">
            <QrCodeBox value={subscribeUrl} size={208} />
            <div className="flex w-full gap-2">
              <Button type="button" variant="outline" className="flex-1" disabled={!validUrl} onClick={handleCopy}>
                <Copy className="h-4 w-4" />
                {t('dashboard.copySubUrl')}
              </Button>
              <Button
                type="button"
                variant="secondary"
                className="flex-1"
                onClick={() => setView('main')}
              >
                {t('common.back')}
              </Button>
            </div>
          </div>
        ) : activeView === 'loon' && validUrl && loonProfileHref && loonNodesHref ? (
          <div className="space-y-3 py-1">
            <div className="flex flex-col gap-2">
              <Button type="button" className="w-full" asChild>
                <a href={loonProfileHref}>
                  <ExternalLink className="h-4 w-4 opacity-80" />
                  {t('dashboard.loonImportProfile')}
                </a>
              </Button>
              <Button type="button" variant="outline" className="w-full" asChild>
                <a href={loonNodesHref}>
                  <ExternalLink className="h-4 w-4 opacity-60" />
                  {t('dashboard.loonImportNodes')}
                </a>
              </Button>
            </div>

            <p className="rounded-lg border border-amber-500/30 bg-amber-500/10 p-3 text-xs leading-relaxed text-foreground/90 break-words">
              {t('dashboard.loonImportNotice')}
            </p>

            <Button
              type="button"
              variant="secondary"
              className="w-full"
              onClick={() => setView('main')}
            >
              {t('common.back')}
            </Button>
          </div>
        ) : (
          <div className="space-y-2.5">
            <div className="grid grid-cols-2 gap-2">
              <Button type="button" variant="outline" disabled={!validUrl} onClick={() => setView('qr')}>
                <QrCode className="h-4 w-4" />
                {t('dashboard.scanQrCode')}
              </Button>
              <Button type="button" disabled={!validUrl} onClick={handleCopy}>
                <Copy className="h-4 w-4" />
                {t('dashboard.copySubUrl')}
              </Button>
            </div>

            <div className="rounded-lg border bg-muted/30 p-2.5 font-mono text-[11px] text-muted-foreground break-all">
              {subscribeUrl || '—'}
            </div>

            <div className="grid grid-cols-2 gap-2 pt-1">
              {clients.map((c) => validUrl ? (
                <Button key={c.name} type="button" variant="outline" size="sm" asChild>
                  <a href={c.href}>
                    <ExternalLink className="h-3.5 w-3.5 opacity-60" />
                    {t('dashboard.importTo', { client: c.name })}
                  </a>
                </Button>
              ) : (
                <Button key={c.name} type="button" variant="outline" size="sm" disabled>
                  {t('dashboard.importTo', { client: c.name })}
                </Button>
              ))}
              {validUrl ? (
                <Button
                  ref={loonTriggerRef}
                  type="button"
                  variant="outline"
                  size="sm"
                  onClick={() => setView('loon')}
                >
                  <ExternalLink className="h-3.5 w-3.5 opacity-60" />
                  {t('dashboard.importTo', { client: 'Loon' })}
                </Button>
              ) : (
                <Button type="button" variant="outline" size="sm" disabled>
                  {t('dashboard.importTo', { client: 'Loon' })}
                </Button>
              )}
            </div>

            <p className="text-xs text-muted-foreground">{t('dashboard.loonProfile')}</p>
            <Button
              type="button"
              variant="ghost"
              className="w-full text-xs text-muted-foreground"
              onClick={() => {
                onOpenChange(false);
                navigate('/knowledge');
              }}
            >
              <BookOpen className="h-3.5 w-3.5" />
              {t('dashboard.viewDocsBtn')}
            </Button>
          </div>
        )}
      </DialogContent>
    </Dialog>
  );
}
