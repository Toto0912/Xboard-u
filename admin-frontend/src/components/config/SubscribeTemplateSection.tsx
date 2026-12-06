import { useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { Loader2, Save } from 'lucide-react';
import { toast } from 'sonner';
import { saveConfig, type ConfigMappings } from '@/api/config';
import { CodeEditor, type CodeLanguage } from '@/components/shared/CodeEditor';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import type { TemplateToolKind } from '@/lib/templateTools';

type TemplateKey = keyof ConfigMappings['subscribe_template'];

const TEMPLATE_DEFS: Array<{
  key: TemplateKey;
  label: string;
  language: CodeLanguage;
  tools: TemplateToolKind;
}> = [
  { key: 'subscribe_template_loon', label: 'Loon', language: 'loon', tools: 'loon' },
  { key: 'subscribe_template_singbox', label: 'sing-box', language: 'json', tools: 'json' },
  { key: 'subscribe_template_clash', label: 'Clash', language: 'yaml', tools: 'yaml' },
  { key: 'subscribe_template_clashmeta', label: 'Clash Meta', language: 'yaml', tools: 'yaml' },
  { key: 'subscribe_template_stash', label: 'Stash', language: 'yaml', tools: 'yaml' },
  { key: 'subscribe_template_surge', label: 'Surge', language: 'conf', tools: 'conf' },
  { key: 'subscribe_template_surfboard', label: 'Surfboard', language: 'conf', tools: 'conf' },
];

export function SubscribeTemplateSection({
  initial,
  meta,
}: {
  meta: ConfigMappings['subscribe_template_meta']['loon'];
  initial: ConfigMappings['subscribe_template'];
}) {
  const { t } = useTranslation();
  const queryClient = useQueryClient();
  const [activeTab, setActiveTab] = useState<TemplateKey>('subscribe_template_singbox');
  const [edits, setEdits] = useState<Partial<Record<TemplateKey, { base: string; value: string | null }>>>({});
  const change = (key: TemplateKey, value: string | null) => {
    setEdits(prev => {
      const next = { ...prev };
      const base = prev[key]?.base ?? initial[key];
      if (value === base) delete next[key];
      else next[key] = { base, value };
      return next;
    });
  };
  const saveMutation = useMutation({
    mutationFn: () => saveConfig(Object.fromEntries(Object.entries(edits).map(([key, edit]) => [key, edit.value]))),
    onSuccess: async () => {
      await queryClient.invalidateQueries({ queryKey: ['admin-config'] });
      setEdits({});
      toast.success(t('common.saveSuccess'));
    },
    onError: (error) => toast.error(error.message),
  });

  return (
    <Card>
      <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-3 space-y-0 border-b px-6 py-4">
        <div>
          <CardTitle className="text-base">{t('config.tabs.subscribe_template')}</CardTitle>
          <CardDescription>{t('config.subscribeTemplateDesc')}</CardDescription>
        </div>
        <Button onClick={() => saveMutation.mutate()} disabled={saveMutation.isPending || !Object.keys(edits).length}>
          {saveMutation.isPending ? (
            <Loader2 className="h-4 w-4 animate-spin" />
          ) : (
            <Save className="h-4 w-4" />
          )}
          {t('common.save')}
        </Button>
      </CardHeader>
      <CardContent className="p-6">
        <Tabs
          value={activeTab}
          onValueChange={(v) => setActiveTab(v as TemplateKey)}
        >
          <TabsList className="flex h-auto flex-wrap justify-start">
            {TEMPLATE_DEFS.map((tpl) => (
              <TabsTrigger key={tpl.key} value={tpl.key}>
                {tpl.label}
              </TabsTrigger>
            ))}
          </TabsList>

          {TEMPLATE_DEFS.map((tpl) => (
            <TabsContent key={tpl.key} value={tpl.key}>
              {tpl.key === 'subscribe_template_loon' && (
                <div className="mb-2 flex flex-wrap items-center gap-2 text-sm">
                  <span>{t('config.loon.' + meta.source)}</span>
                  {meta.error && <span role="alert">{meta.error}</span>}
                  <Button type="button" size="sm" variant="outline" disabled={saveMutation.isPending}
                    onClick={() => change(tpl.key, null)}>{t('config.loon.reset')}</Button>
                  {edits[tpl.key]?.value === null && <span>{t('config.loon.pending')}</span>}
                </div>
              )}
              <CodeEditor
                value={edits[tpl.key] ? (edits[tpl.key]?.value ?? '') : initial[tpl.key] ?? ''}
                language={tpl.language}
                height="460px"
                readOnly={saveMutation.isPending}
                templateTools={tpl.tools}
                onChange={(value) => change(tpl.key, value)}
              />
            </TabsContent>
          ))}
        </Tabs>
      </CardContent>
    </Card>
  );
}
