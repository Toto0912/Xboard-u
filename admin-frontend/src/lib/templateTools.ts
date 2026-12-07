import { parseDocument } from 'yaml';

export type TemplateToolKind =
  | 'json'
  | 'json-array'
  | 'singbox'
  | 'clash'
  | 'yaml'
  | 'conf'
  | 'surfboard'
  | 'loon';

export type ValidationResult =
  | { ok: true; empty?: boolean }
  | { ok: false; message: string };

export interface TemplateDiagnostic {
  startLineNumber: number;
  startColumn: number;
  endLineNumber: number;
  endColumn: number;
  message: string;
  severity?: 'error' | 'warning';
}

export interface TemplateToolOptions {
  allowEmpty?: boolean;
}

const LOON_BUILTINS = new Set([
  'DIRECT',
  'REJECT',
  'REJECT-DROP',
  'REJECT-IMG',
  'REJECT-DICT',
  'REJECT-ARRAY',
]);

function lineDiag(
  line: number,
  message: string,
  col = 1,
  length = 1,
  severity: 'error' | 'warning' = 'error',
): TemplateDiagnostic {
  return {
    startLineNumber: line,
    startColumn: col,
    endLineNumber: line,
    endColumn: col + Math.max(1, length),
    message,
    severity,
  };
}

function splitCsv(value: string): string[] {
  const parts: string[] = [];
  let current = '';
  let inQuotes = false;
  for (let i = 0; i < value.length; i++) {
    const ch = value[i];
    if (ch === '"' && (i === 0 || value[i - 1] !== '\\')) {
      inQuotes = !inQuotes;
      current += ch;
    } else if (ch === ',' && !inQuotes) {
      const trimmed = current.trim();
      if (trimmed) parts.push(trimmed);
      current = '';
    } else {
      current += ch;
    }
  }
  if (inQuotes) {
    throw new Error('Unclosed quote');
  }
  const trimmed = current.trim();
  if (trimmed) parts.push(trimmed);
  return parts;
}

function unquotedEqualsPos(token: string): number {
  let inQuotes = false;
  for (let i = 0; i < token.length; i++) {
    const ch = token[i];
    if (ch === '"' && (i === 0 || token[i - 1] !== '\\')) {
      inQuotes = !inQuotes;
    } else if (ch === '=' && !inQuotes) {
      return i;
    }
  }
  return -1;
}

function stripOuterQuotes(value: string): string {
  const trimmed = value.trim();
  if (trimmed.length >= 2 && trimmed.startsWith('"') && trimmed.endsWith('"')) {
    return trimmed.slice(1, -1).replace(/\\"/g, '"').replace(/\\\\/g, '\\');
  }
  return trimmed;
}

function validateIniSyntax(
  content: string,
  allowSlashComments = false,
): TemplateDiagnostic[] {
  const lines = content.replace(/\r\n?/g, '\n').split('\n');
  let section = '';
  let hasSection = false;

  for (let i = 0; i < lines.length; i++) {
    const raw = lines[i];
    const trimmed = raw.trim();
    const lineNo = i + 1;
    if (
      !trimmed ||
      trimmed.startsWith('#') ||
      trimmed.startsWith(';') ||
      (allowSlashComments && trimmed.startsWith('//'))
    ) {
      continue;
    }

    if (trimmed.startsWith('[')) {
      const match = /^\[([^\[\]]+)\]$/.exec(trimmed);
      if (!match || !match[1].trim()) {
        const startCol = Math.max(1, raw.indexOf('[') + 1);
        return [
          lineDiag(
            lineNo,
            `Line ${lineNo}: invalid section header "${trimmed}"`,
            startCol,
            trimmed.length,
          ),
        ];
      }
      section = match[1].trim().toLowerCase();
      hasSection = true;
      continue;
    }

    if (!section) {
      const col = Math.max(1, raw.search(/\S/) + 1);
      return [
        lineDiag(
          lineNo,
          `Line ${lineNo}: content must appear inside a [Section]`,
          col,
          trimmed.length,
        ),
      ];
    }

    if (section === 'general' && !/^[^=\s][^=]*=/.test(trimmed)) {
      const col = Math.max(1, raw.search(/\S/) + 1);
      return [
        lineDiag(
          lineNo,
          `Line ${lineNo}: expected "key = value" inside [General]`,
          col,
          trimmed.length,
        ),
      ];
    }

    if (
      (section === 'proxy' || section === 'proxy group' || section === 'panel') &&
      !trimmed.startsWith('$') &&
      !/^[^=\s][^=]*=/.test(trimmed)
    ) {
      const col = Math.max(1, raw.search(/\S/) + 1);
      return [
        lineDiag(
          lineNo,
          `Line ${lineNo}: expected "name = value" or placeholder inside [${section}]`,
          col,
          trimmed.length,
        ),
      ];
    }

    if (section === 'rule' && !trimmed.includes(',')) {
      const col = Math.max(1, raw.search(/\S/) + 1);
      return [
        lineDiag(
          lineNo,
          `Line ${lineNo}: expected rule entry with policy in [Rule]`,
          col,
          trimmed.length,
        ),
      ];
    }
  }

  if (!hasSection) {
    return [lineDiag(1, 'Expected at least one [Section]')];
  }

  const missingPlaceholders = ['$proxies', '$proxy_group'].filter(
    (p) => !content.includes(p),
  );
  if (missingPlaceholders.length > 0) {
    return [
      lineDiag(
        1,
        `Optional placeholders omitted (${missingPlaceholders.join(', ')}); static or external sources will be used as configured.`,
        1,
        1,
        'warning',
      ),
    ];
  }

  return [];
}

function validateLoonSyntax(content: string): TemplateDiagnostic[] {
  const lines = content.replace(/\r\n?/g, '\n').split('\n');
  const names = new Set<string>(LOON_BUILTINS);
  const sections = new Map<string, number>();
  const remoteProxies = new Set<string>();
  const localFilters = new Set<string>();
  const scopedFilters = new Map<string, string[]>();
  const groupMembers = new Set<string>();
  const filterSourceRefs: Array<{ line: number; source: string }> = [];
  const policyRefs: Array<{ line: number; name: string }> = [];

  let section = '';
  let proxyLine: number | null = null;
  let remoteLine: number | null = null;
  let panelSource: string | null = null;
  let finalLine: number | null = null;
  let dynamic = false;

  for (let i = 0; i < lines.length; i++) {
    const raw = lines[i];
    const line = raw.trim();
    const lineNo = i + 1;
    if (!line || line.startsWith('#') || line.startsWith(';')) {
      continue;
    }

    const secMatch = /^\[([^\[\]]+)\]$/.exec(line);
    if (secMatch) {
      section = secMatch[1].trim().toLowerCase();
      sections.set(section, lineNo);
      continue;
    }

    if (!section || line.startsWith('[')) {
      return [lineDiag(lineNo, `Loon · line ${lineNo} · Invalid section header`)];
    }
    if (section === 'host' || section === 'dns') {
      return [
        lineDiag(
          lineNo,
          `Loon · line ${lineNo} · [${section}] changes existing node subscriptions`,
        ),
      ];
    }
    if (section === 'general' && !/^[\w.-]+\s*=\s*\S/.test(line)) {
      return [
        lineDiag(
          lineNo,
          `Loon · line ${lineNo} · Expected setting = value in [General]`,
        ),
      ];
    }
    if (section === 'proxy' && line === '$proxies') {
      if (proxyLine !== null) {
        return [lineDiag(lineNo, `Loon · line ${lineNo} · Duplicate $proxies`)];
      }
      proxyLine = lineNo;
      continue;
    }

    if (
      section === 'proxy' ||
      section === 'proxy group' ||
      section === 'remote proxy' ||
      section === 'remote filter' ||
      section === 'proxy chain'
    ) {
      const eqIdx = line.indexOf('=');
      if (eqIdx < 0) {
        return [lineDiag(lineNo, `Loon · line ${lineNo} · Expected name = value`)];
      }
      const name = line.slice(0, eqIdx).trim();
      const value = line.slice(eqIdx + 1).trim();
      const upperName = name.toUpperCase();
      if (!name || !value || names.has(upperName)) {
        return [
          lineDiag(
            lineNo,
            `Loon · line ${lineNo} · Empty or duplicate name: ${name}`,
          ),
        ];
      }
      names.add(upperName);

      if (section === 'remote proxy') {
        remoteProxies.add(upperName);
        const firstPart = value.split(',', 2)[0].trim();
        if (firstPart === '$loon_nodes_url') {
          if (remoteLine !== null) {
            return [
              lineDiag(
                lineNo,
                `Loon · line ${lineNo} · Duplicate panel node subscription`,
              ),
            ];
          }
          remoteLine = lineNo;
          panelSource = upperName;
        }
        continue;
      }

      if (section === 'remote filter') {
        let tokens: string[];
        try {
          tokens = splitCsv(value);
        } catch (err) {
          return [
            lineDiag(
              lineNo,
              `Loon · line ${lineNo} · ${err instanceof Error ? err.message : 'Invalid filter syntax'}`,
            ),
          ];
        }
        const rawType = tokens.shift() ?? '';
        const filterType = rawType.trim().toLowerCase();
        if (
          filterType !== 'nameregex' &&
          filterType !== 'namekeyword' &&
          filterType !== 'nodeselect'
        ) {
          return [
            lineDiag(
              lineNo,
              `Loon · line ${lineNo} · Unsupported remote filter type: ${rawType}`,
            ),
          ];
        }
        const sources: string[] = [];
        let hasFilterKey = false;
        for (const token of tokens) {
          const eqPos = unquotedEqualsPos(token);
          if (eqPos >= 0) {
            const paramKey = token.slice(0, eqPos).trim();
            const paramVal = token.slice(eqPos + 1).trim();
            if (paramKey.toLowerCase() === 'filterkey') {
              const unquotedVal = stripOuterQuotes(paramVal);
              if (!unquotedVal && filterType !== 'nodeselect') {
                return [
                  lineDiag(
                    lineNo,
                    `Loon · line ${lineNo} · Empty FilterKey in [Remote Filter]`,
                  ),
                ];
              }
              if (unquotedVal) {
                hasFilterKey = true;
              }
            }
          } else {
            const sourceName = stripOuterQuotes(token);
            if (!sourceName) {
              return [
                lineDiag(
                  lineNo,
                  `Loon · line ${lineNo} · Empty remote source in [Remote Filter]`,
                ),
              ];
            }
            sources.push(sourceName.toUpperCase());
            filterSourceRefs.push({ line: lineNo, source: sourceName });
          }
        }
        if (filterType !== 'nodeselect' && !hasFilterKey) {
          return [
            lineDiag(
              lineNo,
              `Loon · line ${lineNo} · Missing FilterKey in [Remote Filter]`,
            ),
          ];
        }
        if (sources.length === 0) {
          localFilters.add(upperName);
        } else {
          scopedFilters.set(upperName, sources);
        }
        continue;
      }

      if (section !== 'proxy group') {
        continue;
      }

      let parts: string[];
      try {
        parts = splitCsv(value);
      } catch (err) {
        return [
          lineDiag(
            lineNo,
            `Loon · line ${lineNo} · ${err instanceof Error ? err.message : 'Invalid group syntax'}`,
          ),
        ];
      }
      const groupType = (parts.shift() ?? '').trim().toLowerCase();
      if (parts.includes('$proxy_group')) {
        if (!['select', 'fallback', 'url-test', 'load-balance'].includes(groupType)) {
          return [
            lineDiag(lineNo, `Loon · line ${lineNo} · Unsupported dynamic group type`),
          ];
        }
        dynamic = true;
      }
      for (const part of parts) {
        if (part === '$proxy_group' || unquotedEqualsPos(part) >= 0) {
          continue;
        }
        const member = stripOuterQuotes(part);
        groupMembers.add(member.toUpperCase());
        policyRefs.push({ line: lineNo, name: member });
      }
    } else if (section === 'rule') {
      if (finalLine !== null) {
        return [lineDiag(lineNo, `Loon · line ${lineNo} · FINAL must be last in [Rule]`)];
      }
      const parts = line.split(',').map((p) => p.trim());
      if (parts[0].toUpperCase() === 'FINAL') {
        finalLine = lineNo;
      }
      while (
        parts.length > 1 &&
        ['no-resolve', 'force-remote-dns'].includes(parts[parts.length - 1].toLowerCase())
      ) {
        parts.pop();
      }
      policyRefs.push({ line: lineNo, name: parts[parts.length - 1] });
    } else if (section === 'remote rule') {
      const policyMatch = /,\s*policy\s*=\s*([^,]+)/i.exec(line);
      if (!/^https?:\/\/[^,\s]+,/i.test(line) || !policyMatch) {
        return [
          lineDiag(lineNo, `Loon · line ${lineNo} · Expected rule URL and policy`),
        ];
      }
      policyRefs.push({ line: lineNo, name: policyMatch[1].trim() });
    }
  }

  for (const req of ['general', 'proxy', 'proxy group', 'rule']) {
    if (!sections.has(req)) {
      return [lineDiag(1, `Loon · missing [${req}]`)];
    }
  }

  for (const ref of filterSourceRefs) {
    if (!remoteProxies.has(ref.source.toUpperCase())) {
      return [
        lineDiag(
          ref.line,
          `Loon · line ${ref.line} · Undefined remote proxy source: ${ref.source}`,
        ),
      ];
    }
  }

  if (remoteLine !== null) {
    if (proxyLine !== null || dynamic) {
      return [
        lineDiag(
          remoteLine,
          `Loon · line ${remoteLine} · Do not mix remote and inline panel nodes`,
        ),
      ];
    }
    const panelMembers = new Set<string>();
    if (panelSource) panelMembers.add(panelSource);
    for (const [filterName, sources] of scopedFilters.entries()) {
      if (panelSource && sources.includes(panelSource)) {
        panelMembers.add(filterName);
      }
    }
    const hasPanelRef = [...groupMembers].some((m) => panelMembers.has(m));
    if (!hasPanelRef) {
      const pgLine = sections.get('proxy group') ?? 1;
      return [
        lineDiag(
          pgLine,
          `Loon · line ${pgLine} · Reference the panel subscription or its named filter`,
        ),
      ];
    }
  } else if (proxyLine === null) {
    const pLine = sections.get('proxy') ?? 1;
    return [
      lineDiag(
        pLine,
        `Loon · line ${pLine} · Expected $proxies or a $loon_nodes_url remote subscription`,
      ),
    ];
  } else if (!dynamic && ![...groupMembers].some((m) => localFilters.has(m))) {
    const pgLine = sections.get('proxy group') ?? 1;
    return [
      lineDiag(
        pgLine,
        `Loon · line ${pgLine} · Expected $proxy_group or a local node filter in [Proxy Group]`,
      ),
    ];
  }

  if (finalLine === null) {
    const rLine = sections.get('rule') ?? 1;
    return [lineDiag(rLine, `Loon · line ${rLine} · Missing FINAL in [Rule]`)];
  }

  for (const ref of policyRefs) {
    if (!names.has(ref.name.toUpperCase())) {
      return [
        lineDiag(
          ref.line,
          `Loon · line ${ref.line} · Undefined policy: ${ref.name}`,
        ),
      ];
    }
  }

  return [];
}

function parseYamlDocument(kind: 'yaml' | 'clash', content: string) {
  return parseDocument(content, {
    uniqueKeys: true,
    merge: kind === 'clash',
  });
}

export function getTemplateDiagnostics(
  kind: TemplateToolKind,
  content: string,
  options?: TemplateToolOptions,
): TemplateDiagnostic[] {
  const allowEmpty = options?.allowEmpty ?? kind === 'loon';
  if (!content.trim()) {
    if (allowEmpty) return [];
    return [lineDiag(1, 'Template content is empty')];
  }

  if (kind === 'json' || kind === 'json-array' || kind === 'singbox') {
    try {
      const parsed: unknown = JSON.parse(content);
      const expectArray = kind === 'json-array';
      if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed) !== expectArray) {
        return [
          lineDiag(
            1,
            expectArray ? 'JSON root must be an array' : 'JSON root must be an object',
          ),
        ];
      }
      if (kind === 'singbox') {
        const obj = parsed as Record<string, unknown>;
        if (!Array.isArray(obj.outbounds)) {
          return [lineDiag(1, 'sing-box · "outbounds" must be an array')];
        }
        for (let i = 0; i < obj.outbounds.length; i++) {
          const item = obj.outbounds[i];
          if (!item || typeof item !== 'object' || Array.isArray(item)) {
            return [lineDiag(1, `sing-box · outbounds[${i}] must be an object`)];
          }
          const rec = item as Record<string, unknown>;
          if (typeof rec.type !== 'string' || !rec.type.trim()) {
            return [
              lineDiag(1, `sing-box · outbounds[${i}].type must be a non-empty string`),
            ];
          }
          if (
            (rec.type === 'selector' || rec.type === 'urltest') &&
            (!Array.isArray(rec.outbounds) ||
              rec.outbounds.some((m) => typeof m !== 'string'))
          ) {
            return [
              lineDiag(
                1,
                `sing-box · outbounds[${i}].outbounds must be an array of strings`,
              ),
            ];
          }
        }
        if (
          obj.route !== undefined &&
          obj.route !== null &&
          (typeof obj.route !== 'object' || Array.isArray(obj.route))
        ) {
          return [lineDiag(1, 'sing-box · "route" must be an object')];
        }
      }
      return [];
    } catch (err) {
      return [lineDiag(1, err instanceof Error ? err.message : 'Invalid JSON')];
    }
  }

  if (kind === 'yaml' || kind === 'clash') {
    try {
      const doc = parseYamlDocument(kind, content);
      if (doc.errors.length > 0) {
        return doc.errors.map((err) => {
          const start = err.linePos?.[0] ?? { line: 1, col: 1 };
          const end = err.linePos?.[1] ?? {
            line: start.line,
            col: start.col + 1,
          };
          return {
            startLineNumber: start.line,
            startColumn: start.col,
            endLineNumber: end.line,
            endColumn: Math.max(end.col, start.col + 1),
            message: err.message,
            severity: 'error',
          };
        });
      }
      const js = doc.toJS();
      if (!js || typeof js !== 'object' || Array.isArray(js)) {
        return [lineDiag(1, 'YAML root must be a mapping object')];
      }
      if (kind === 'clash') {
        const obj = js as Record<string, unknown>;
        if (!Array.isArray(obj['proxy-groups'])) {
          return [lineDiag(1, 'Clash · "proxy-groups" must be a list')];
        }
        for (let i = 0; i < obj['proxy-groups'].length; i++) {
          const g = obj['proxy-groups'][i];
          if (!g || typeof g !== 'object' || Array.isArray(g)) {
            return [lineDiag(1, `Clash · proxy-groups[${i}] must be a mapping`)];
          }
          const rec = g as Record<string, unknown>;
          if (typeof rec.name !== 'string' || !rec.name.trim()) {
            return [
              lineDiag(1, `Clash · proxy-groups[${i}].name must be a non-empty string`),
            ];
          }
          if (typeof rec.type !== 'string' || !rec.type.trim()) {
            return [
              lineDiag(1, `Clash · proxy-groups[${i}].type must be a non-empty string`),
            ];
          }
        }
        if (
          obj.proxies !== undefined &&
          obj.proxies !== null &&
          !Array.isArray(obj.proxies)
        ) {
          return [lineDiag(1, 'Clash · "proxies" must be a list')];
        }
        if (obj.rules !== undefined && obj.rules !== null && !Array.isArray(obj.rules)) {
          return [lineDiag(1, 'Clash · "rules" must be a list')];
        }
      }
      return [];
    } catch (err) {
      return [lineDiag(1, err instanceof Error ? err.message : 'Invalid YAML')];
    }
  }

  if (kind === 'loon') {
    return validateLoonSyntax(content);
  }

  return validateIniSyntax(content, kind === 'surfboard');
}

export function validateTemplate(
  kind: TemplateToolKind,
  content: string,
  options?: TemplateToolOptions,
): ValidationResult {
  const allowEmpty = options?.allowEmpty ?? kind === 'loon';
  if (allowEmpty && !content.trim()) {
    return { ok: true, empty: true };
  }
  const diagnostics = getTemplateDiagnostics(kind, content, options).filter(
    (d) => d.severity !== 'warning',
  );
  if (diagnostics.length > 0) {
    return { ok: false, message: diagnostics[0].message };
  }
  return { ok: true };
}

export function formatTemplate(
  kind: TemplateToolKind,
  content: string,
  options?: TemplateToolOptions,
): string {
  const allowEmpty = options?.allowEmpty ?? kind === 'loon';
  if (!content.trim()) {
    if (allowEmpty) return '';
    throw new Error('Template content is empty');
  }

  if (kind === 'json' || kind === 'json-array' || kind === 'singbox') {
    const parsed: unknown = JSON.parse(content);
    const expectArray = kind === 'json-array';
    if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed) !== expectArray) {
      throw new Error(expectArray ? 'JSON root must be an array' : 'JSON root must be an object');
    }
    return `${JSON.stringify(parsed, null, 2)}\n`;
  }

  if (kind === 'yaml' || kind === 'clash') {
    const doc = parseYamlDocument(kind, content);
    if (doc.errors.length > 0) {
      const first = doc.errors[0];
      const pos = first.linePos?.[0];
      const loc = pos ? `Line ${pos.line}, Col ${pos.col}: ` : '';
      throw new Error(`${loc}${first.message}`);
    }
    doc.toJS();
    return doc.toString({ indent: 2, lineWidth: 0 });
  }

  const diags = getTemplateDiagnostics(kind, content, options).filter(
    (d) => d.severity !== 'warning',
  );
  if (diags.length > 0) {
    throw new Error(diags[0].message);
  }

  const rawLines = content.replace(/\r\n?/g, '\n').split('\n');
  const out: string[] = [];

  for (const rawLine of rawLines) {
    const line = rawLine.replace(/[ \t]+$/g, '');
    const trimmed = line.trim();

    if (!trimmed) {
      if (out.length > 0 && out[out.length - 1] !== '') {
        out.push('');
      }
      continue;
    }

    const isSection = trimmed.startsWith('[') && trimmed.endsWith(']');
    if (isSection && out.length > 0) {
      const prev = out[out.length - 1];
      const prevTrimmed = prev.trim();
      const isComment =
        prevTrimmed.startsWith('#') ||
        prevTrimmed.startsWith(';') ||
        (kind === 'surfboard' && prevTrimmed.startsWith('//'));
      if (prev !== '' && !isComment) {
        out.push('');
      }
    }

    out.push(line);
  }

  while (out.length > 0 && out[out.length - 1] === '') {
    out.pop();
  }

  return `${out.join('\n')}\n`;
}
