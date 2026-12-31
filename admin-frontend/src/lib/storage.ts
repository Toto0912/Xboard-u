const STORAGE_PREFIX = 'Xboard_';
const ACCESS_TOKEN_KEY = 'access_token';

interface StoredRecord<T> {
  value: T;
  time: number;
  expire: number | null;
}

function fullKey(key: string): string {
  return `${STORAGE_PREFIX}${key}`.toUpperCase();
}

export function getStoredToken(): string | null {
  const key = fullKey(ACCESS_TOKEN_KEY);
  let raw: string | null;
  try {
    raw = localStorage.getItem(key);
  } catch {
    return null;
  }
  if (!raw) return null;

  try {
    const parsed = JSON.parse(raw) as StoredRecord<string>;
    if (parsed.expire !== null && parsed.expire !== undefined && parsed.expire <= Date.now()) {
      removeStoredToken();
      return null;
    }
    return typeof parsed.value === 'string' && parsed.value ? parsed.value : null;
  } catch {
    removeStoredToken();
    return null;
  }
}

/**
 * Persist Sanctum Bearer token in the exact legacy Xboard_ACCESS_TOKEN format
 * so existing sessions and other panel pages remain compatible.
 */
export function setStoredToken(token: string, ttlSeconds: number | null = null): void {
  const key = fullKey(ACCESS_TOKEN_KEY);
  const payload: StoredRecord<string> = {
    value: token,
    time: Date.now(),
    expire: ttlSeconds !== null ? Date.now() + ttlSeconds * 1000 : null,
  };
  localStorage.setItem(key, JSON.stringify(payload));
}

export function removeStoredToken(): void {
  try {
    localStorage.removeItem(fullKey(ACCESS_TOKEN_KEY));
  } catch {
    // Storage may have been disabled after sign-in. Still clear the in-memory session.
  }
}
