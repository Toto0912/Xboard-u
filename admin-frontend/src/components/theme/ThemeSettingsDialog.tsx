import { Fragment, useEffect, useId, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { Loader2 } from 'lucide-react';
import type { ThemeConfigField } from '@/api/theme';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { cn } from '@/lib/utils';
import { Textarea } from '@/components/ui/textarea';

interface Props {
  name: string;
  description: string;
  fields: (ThemeConfigField & { hint?: string; group?: string; enabled_by?: string })[];
  values: Record<string, unknown> | null;
  saving: boolean;
  error?: { field: string; message: string };
  onChange: (field: string, value: string) => void;
  onToggle?: (field: string, value: boolean) => void;
  onSave: () => void;
  onClose: () => void;
}

export function ThemeSettingsDialog({ name, description, fields, values, saving, error, onChange, onToggle, onSave, onClose }: Props) {
  const { t } = useTranslation();
  const prefix = useId();
  const longForm = !!onToggle && fields.length > 5;
  const invalidInput = useRef<HTMLInputElement>(null);
  useEffect(() => {
    invalidInput.current?.focus();
  }, [error?.field]);
  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent className={cn('max-h-[85vh] max-w-xl grid-cols-1 overflow-y-auto',
        longForm && 'flex max-h-[90dvh] flex-col')}>
        <DialogHeader>
          <DialogTitle className="wrap-anywhere pr-5">{name} — {t('themePage.configure')}</DialogTitle>
          <DialogDescription>{longForm ? t('appearance.sharedSettings') : description}</DialogDescription>
        </DialogHeader>
        {!values ? (
          <Skeleton className="h-36 w-full" />
        ) : (
          <form className={longForm ? 'flex min-h-36 flex-col gap-4' : 'space-y-4'}
            onSubmit={(event) => { event.preventDefault(); onSave(); }}>
            <div className={cn('space-y-4', longForm && '-mx-3 min-h-0 overflow-y-auto overscroll-contain px-3 py-1')}>
              {fields.map(({ field_name: key, field_type: type, label, select_options, placeholder, hint: note, group, enabled_by }, index) => {
                const hint = longForm && key === 'background_url' ? description : note;
                const value = String(values[key] ?? '');
                const toggle = type === 'switch' && onToggle;
                const inactive = !!(onToggle && enabled_by && values[enabled_by] !== true);
                const id = prefix + '-' + index;
                const message = error?.field === key ? error.message : undefined;
                return (
                  <Fragment key={key}>
                    {onToggle && group && (
                      <h3 className={cn('wrap-anywhere text-base font-semibold', index > 0 && 'border-t pt-4')}>{group}</h3>
                    )}
                    <div className={cn(
                      toggle ? 'flex min-h-8 items-center justify-between gap-4' : 'grid grid-cols-1 gap-1.5',
                      longForm && !toggle && 'sm:grid-cols-[minmax(0,1fr)_minmax(0,2fr)] sm:items-center sm:gap-x-4',
                    )}>
                      <Label htmlFor={id} className={cn('wrap-anywhere leading-snug', inactive && 'text-muted-foreground')}>
                        {label}
                      </Label>
                      {toggle ? (
                        <Switch id={id} type="button" checked={values[key] === true} disabled={saving}
                          onCheckedChange={(checked) => toggle(key, checked)} />
                      ) : type === 'select' && select_options ? (
                        <Select disabled={saving || inactive} value={value} onValueChange={(v) => onChange(key, v)}>
                          <SelectTrigger id={id} aria-describedby={hint ? id + '-hint' : undefined}
                            className="h-auto min-h-9 text-left [&>span]:wrap-anywhere [&>span]:whitespace-normal">
                            <SelectValue placeholder={placeholder} />
                          </SelectTrigger>
                          <SelectContent className="max-w-[calc(100vw-2rem)]">
                            {Object.entries(select_options).map(([optVal, optLabel]) => (
                              <SelectItem key={optVal} value={optVal} className="wrap-anywhere">{optLabel}</SelectItem>
                            ))}
                          </SelectContent>
                        </Select>
                      ) : type === 'textarea' ? (
                        <Textarea id={id} rows={5} readOnly={saving} placeholder={placeholder} value={value}
                          onChange={(e) => onChange(key, e.target.value)} />
                      ) : (
                        <Input ref={message ? invalidInput : undefined} id={id} readOnly={saving} placeholder={placeholder} value={value}
                          aria-invalid={message ? true : undefined}
                          aria-describedby={message ? id + '-error' : hint ? id + '-hint' : undefined}
                          onChange={(e) => onChange(key, e.target.value)} />
                      )}
                      {typeof hint === 'string' && hint && <p id={id + '-hint'} className="col-span-full text-xs text-muted-foreground">{hint}</p>}
                      {message && <p id={id + '-error'} role="alert" className="col-span-full text-xs text-destructive">{message}</p>}
                    </div>
                  </Fragment>
                );
              })}
            </div>
            <div className={cn('flex shrink-0 justify-end gap-2', longForm ? 'border-t pt-4' : 'pt-2')}>
              <Button type="button" variant="outline" onClick={onClose}>
                {t(saving ? 'common.close' : 'common.cancel')}
              </Button>
              <Button type="submit" disabled={saving}>
                {saving && <Loader2 className="h-4 w-4 animate-spin" />}
                {t('common.save')}
              </Button>
            </div>
          </form>
        )}
      </DialogContent>
    </Dialog>
  );
}
