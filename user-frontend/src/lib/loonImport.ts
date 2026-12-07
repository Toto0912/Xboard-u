export type LoonImportMode = 'profile' | 'nodes';

export function isValidSubscribeUrl(subscribeUrl: string): boolean {
  if (!subscribeUrl || /[\s\u0000-\u001f\u007f]/.test(subscribeUrl)) {
    return false;
  }
  try {
    const parsed = new URL(subscribeUrl);
    return (
      (parsed.protocol === 'http:' || parsed.protocol === 'https:') &&
      parsed.hostname.length > 0
    );
  } catch {
    return false;
  }
}

function decodeParamKey(rawKey: string): string {
  const plusAsSpace = rawKey.replace(/\+/g, ' ');
  try {
    return decodeURIComponent(plusAsSpace);
  } catch {
    return plusAsSpace;
  }
}

export function buildLoonTargetUrl(
  subscribeUrl: string,
  mode: LoonImportMode,
): string | null {
  if (!isValidSubscribeUrl(subscribeUrl)) {
    return null;
  }

  // Preserve the spelling of existing parameters in public, signed, and reverse-proxied URLs.
  const hashIdx = subscribeUrl.indexOf('#');
  const address = hashIdx < 0 ? subscribeUrl : subscribeUrl.slice(0, hashIdx);
  const fragment = hashIdx < 0 ? '' : subscribeUrl.slice(hashIdx);

  const queryStart = address.indexOf('?');
  const path = queryStart < 0 ? address : address.slice(0, queryStart);
  const query = queryStart < 0 ? '' : address.slice(queryStart + 1);

  const params = query
    .split('&')
    .filter((param) => {
      if (!param) return false;
      const eqIdx = param.indexOf('=');
      const rawKey = eqIdx < 0 ? param : param.slice(0, eqIdx);
      const key = decodeParamKey(rawKey);
      return key !== 'flag' && key !== 'loon_nodes';
    });

  params.push(mode === 'profile' ? 'flag=loon' : 'loon_nodes=1');

  return `${path}?${params.join('&')}${fragment}`;
}

export function getLoonImportUrl(
  subscribeUrl: string,
  mode: LoonImportMode,
): string | null {
  const target = buildLoonTargetUrl(subscribeUrl, mode);
  if (!target) {
    return null;
  }
  const param = mode === 'profile' ? 'sub' : 'nodelist';
  return `loon://import?${param}=${encodeURIComponent(target)}`;
}
