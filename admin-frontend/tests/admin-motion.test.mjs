import { test } from 'node:test';
import assert from 'node:assert/strict';
import { noMotion, playback, preferenceKey, readChoice, readPresets, saveChoice } from '../src/lib/adminMotion.ts';

const read = (map) => readPresets((key) => map[key.slice('--xb-fx-'.length)] ?? '');
const markers = {
  version: ' 1 ',
  menu: 'slide', sidebar: 'smooth', page: 'fade', card: 'rise', 'card-hover': 'lift',
  button: 'press', dialog: 'fade', dropdown: 'fade', 'table-row': 'highlight',
};

test('computed preset values are exact, normalized and replace the entire snapshot', () => {
  assert.deepEqual(read(markers), {
    interactions: 'menu sidebar page card card-hover button dialog dropdown table-row',
  });
  assert.deepEqual(read({ version: '1', card: 'rise' }), { interactions: 'card' });
  assert.deepEqual(read({}), noMotion);
  for (const entries of [
    { version: '2' }, { menu: 'slide 200ms' }, { dialog: 'slide' }, { 'table-row': 'pulse' },
  ]) assert.deepEqual(read({ ...markers, ...entries }), noMotion);
});

test('playback respects the nine interactions and all stop conditions', () => {
  const fx = read(markers);
  const active = { enabled: true, visible: true, pending: false, blocked: false, reduced: false, stopped: false };
  assert.deepEqual(playback(fx, active), {
    permission: 'on', interactions: fx.interactions, session: fx, custom: true,
  });
  for (const reason of [{ enabled: false }, { visible: false }, { reduced: true }, { stopped: true }, { blocked: true }, { pending: true }]) {
    const stopped = playback(fx, { ...active, ...reason });
    assert.equal(stopped.permission, reason.pending ? 'pending' : 'off');
    assert.equal(stopped.session, null);
    assert.equal(stopped.custom, false);
    assert.equal(stopped.interactions, '');
  }
  assert.equal(playback(noMotion, active).permission, 'on');
  assert.equal(playback(noMotion, active).custom, true);
  assert.deepEqual(playback(fx, { ...active, solid: true }), {
    permission: 'on', interactions: fx.interactions, session: fx, custom: false,
  });
  assert.equal(playback(fx, { ...active, reduced: true }).permission, 'off');
});

test('account preference uses a normalized panel path and a positive decimal string only', () => {
  assert.equal(preferenceKey('/', '23'), 'xboard_admin_motion:v1:%2F:23');
  assert.equal(preferenceKey('https://example.test/portal///?x=1#/users', '45'), 'xboard_admin_motion:v1:%2Fportal%2F:45');
  for (const id of [23, '0', '023', null, '-7', '1.2', 'user@example.test']) assert.equal(preferenceKey('/', id), null);
});

test('absent, invalid and inaccessible preferences do not leak across accounts or write defaults', () => {
  const original = Object.getOwnPropertyDescriptor(globalThis, 'localStorage');
  const data = new Map();
  const store = { getItem: (k) => data.get(k) ?? null, setItem: (k, v) => data.set(k, v) };
  Object.defineProperty(globalThis, 'localStorage', { configurable: true, value: store });
  try {
    assert.equal(readChoice('a').enabled, true);
    assert.equal(data.size, 0);
    saveChoice('a', false);
    assert.equal(data.get('a'), '0');
    assert.equal(readChoice('b').enabled, true);
    data.set('b', 'broken');
    assert.equal(readChoice('b').enabled, false);
    store.getItem = store.setItem = () => { throw new Error('denied'); };
    assert.deepEqual(readChoice('b'), { key: 'b', enabled: false, temporary: true });
    assert.deepEqual(saveChoice('b', true), { key: 'b', enabled: true, temporary: true });
    assert.equal(data.get('b'), 'broken');
  } finally {
    if (original) Object.defineProperty(globalThis, 'localStorage', original);
    else delete globalThis.localStorage;
  }
});
