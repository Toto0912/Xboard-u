import test from 'node:test';
import assert from 'node:assert/strict';
import { getEventListeners } from 'node:events';
import { readFileSync } from 'node:fs';
import { QueryClient } from '@tanstack/react-query';
import { createThemeConfigEditor, matchesUserTheme } from '../src/lib/themeConfig.ts';
import {
  applicationMode, readDescriptor, sameAppearance, appearanceFields, appearancesKey, currentReviewFields, formSettings, hasBackground, reviewFields,
  canWrite, confirmWrite, parseAppearances, readUpdate, validBackground, withDeadline, writeTimeout,
} from '../src/lib/appearance.ts';

const expected = 'b'.repeat(64);
const revision = '1'.repeat(32);
const plain = { theme_color: 'default', background_url: '' };
const common = { extension: 'none', settings: plain, expected };
const builtin = { ...common, id: 'default', kind: 'builtin', name: 'Xboard', version: '2.5.1' };
const json = { ...common, id: '001', kind: 'json', name: 'Ocean' };
const zip = {
  ...common, id: 'aurora', kind: 'zip', name: 'Aurora', version: '1.0.0', revision,
};
const raw = {
  themes: [builtin, json, zip], active: 'default', invalid: [], invalidPackages: [], zipStorage: 'ready',
};
const list = parseAppearances(raw);
const file = new File(['payload'], 'Aurora.ZIP');
const review = {
  expected, from_extension: 'none', to_extension: 'none',
  id: zip.id, name: zip.name, from: zip.version, to: '1.1.0', revision, active: false, confirmation: '4'.repeat(64), reset_fields: [],
};
const update = { kind: 'upload', file, review };
const enable = { kind: 'activate', target: zip };
const remove = { kind: 'delete', target: zip };

test('An upload review waits on the existing list read without starting another GET', async (t) => {
  const client = new QueryClient();
  t.after(() => client.clear());
  client.setQueryData(appearancesKey, { ...list, active: zip.id });
  let reads = 0;
  const pending = Promise.withResolvers();
  const refresh = client.fetchQuery({
    queryKey: appearancesKey,
    queryFn: () => { reads++; return pending.promise; },
  });
  assert.equal(currentReviewFields(client, review, key => key), undefined);
  pending.resolve(list);
  await refresh;
  assert.deepEqual(currentReviewFields(client, review, key => key), []);
  assert.equal(reads, 1);
});

test('A failed refresh cannot authorize an upgrade from cached fields', async (t) => {
  const client = new QueryClient();
  t.after(() => client.clear());
  client.setQueryData(appearancesKey, list);
  const pending = Promise.withResolvers();
  const refresh = client.fetchQuery({ queryKey: appearancesKey, queryFn: () => pending.promise, retry: false });
  assert.equal(currentReviewFields(client, review, key => key), undefined);
  pending.reject(new Error('list unavailable'));
  await assert.rejects(refresh, /list unavailable/);
  assert.deepEqual(client.getQueryData(appearancesKey), list);
  assert.equal(currentReviewFields(client, review, key => key), undefined);
  await client.fetchQuery({ queryKey: appearancesKey, queryFn: async () => list });
  assert.deepEqual(currentReviewFields(client, review, key => key), []);
});

test('A completed preflight is rechecked against the result of every subsequent read', async (t) => {
  const client = new QueryClient();
  t.after(() => client.clear());
  const fields = () => currentReviewFields(client, review, key => key);
  client.setQueryData(appearancesKey, list);
  assert.deepEqual(fields(), []);
  await client.invalidateQueries({ queryKey: appearancesKey, refetchType: 'none' });
  assert.equal(fields(), undefined);
  const pending = Promise.withResolvers();
  const refresh = client.fetchQuery({ queryKey: appearancesKey, queryFn: () => pending.promise });
  assert.equal(fields(), undefined);
  pending.resolve({ ...list, active: zip.id });
  await refresh;
  assert.equal(fields(), null);
  for (const change of [{ version: review.to }, { revision: 'e'.repeat(32) }]) {
    client.setQueryData(appearancesKey, { ...list, themes: [builtin, { ...zip, ...change }] });
    assert.equal(fields(), null);
  }
  client.setQueryData(appearancesKey, { ...list, saved: true });
  assert.equal(fields(), undefined);
});

test('User theme reviews require the same installed package, version and activation state', () => {
  const prompt = { ...review, id: 'Sun', name: 'Sun', revision: null };
  const theme = { name: 'Sun', version: review.from, is_system: false };
  const data = { themes: { Sun: theme }, active: 'Xboard' };
  assert.equal(matchesUserTheme(data, prompt), true);
  assert.equal(matchesUserTheme({ ...data, active: 'Sun' }, prompt), false);
  assert.equal(matchesUserTheme({ ...data, themes: {} }, prompt), false);
  for (const change of [{ name: 'Moon' }, { version: review.to }, { is_system: true }]) {
    assert.equal(matchesUserTheme({ ...data, themes: { Sun: { ...theme, ...change } } }, prompt), false);
  }
});

test('Only a complete, typed list can unlock the admin actions', () => {
  assert.equal(list.themes[1].id, '001');
  const legacy = { ...zip, light: {}, dark: {}, previewUrl: '/_xb/appearance/' + revision + '/preview' };
  assert.deepEqual(parseAppearances({ ...raw, themes: [builtin, legacy] }).themes[1], zip);
  for (const value of [null, {}, { ...raw, active: 1 }, { ...raw, active: 'other' }, { ...raw, themes: [json] },
    { ...raw, themes: [builtin, builtin] }, { ...raw, invalidPackages: undefined }, { ...raw, zipStorage: undefined },
    { ...raw, zipStorage: 'later' }, { ...raw, zipStorage: 'unavailable' }, { ...raw, invalid: [123] }]) {
    assert.throws(() => parseAppearances(value));
  }
  for (const patch of [{ id: 1 }, { name: [] }, { expected: undefined }, { revision: 'wrong' },
    { kind: 'json' }, { kind: 'other' }, { version: 'v1.0' }]) {
    assert.throws(() => parseAppearances({ ...raw, themes: [builtin, { ...zip, ...patch }] }));
  }
});

test('An unversioned API must not be mistaken for a static JSON theme list', () => {
  assert.throws(() => parseAppearances({
    active: '001', themes: [{ id: 'default' }, { id: '001', name: 'Old' }], invalid: [],
  }));
  for (const patch of [{ extension: undefined }, { extension: 'unknown' }, { settings: undefined }]) {
    assert.throws(() => parseAppearances({ ...raw, themes: [builtin, { ...zip, ...patch }] }));
  }
  assert.throws(() => parseAppearances({ ...raw, themes: [builtin, { ...json, extension: 'js' }] }));
});

test('Only a preview bound to the current settings and source can grant extension trust', () => {
  const data = { requires_confirmation: true, ...review };
  for (const patch of [{ expected: undefined }, { expected: 'short' }, { from_extension: 'third' }, { to_extension: undefined }]) {
    assert.throws(() => readUpdate({ ...data, ...patch }, true));
  }
  for (const patch of [{ expected: 'a'.repeat(64) }, { name: 'Another theme' }, { from_extension: 'js' }]) {
    const stale = readUpdate({ ...data, ...patch }, true);
    assert.equal(reviewFields(list, stale, x => x), null);
    assert.equal(canWrite(list, { ...update, review: stale }), false);
  }
  for (const extension of ['none', 'css', 'js', 'both']) {
    const ask = readUpdate({ ...data, active: true, to_extension: extension }, true);
    const reply = { active: zip.id, revision: 'a'.repeat(32), extension, css: 'x{}', settings: plain, version: ask.to };
    assert.equal(confirmWrite({ ...update, review: ask }, reply).extension, extension);
    for (const unexpected of [undefined, extension === 'js' ? 'css' : 'js']) {
      assert.throws(() => confirmWrite({ ...update, review: ask }, { ...reply, extension: unexpected }));
    }
  }
});

test('Only valid, unchanged inactive ZIPs support activation and deletion', () => {
  for (const action of [enable, remove]) {
    assert.ok(canWrite(list, action));
    for (const state of [{ saved: true }, { active: zip.id }, { themes: [builtin, json] },
      { themes: [builtin, { ...zip, expected: 'c'.repeat(64) }] },
      { themes: [builtin, { ...zip, revision: '2'.repeat(32) }] }]) {
      assert.equal(canWrite({ ...list, ...state }, action), false);
    }
  }
  assert.equal(canWrite(list, { ...update, file: new File([], 'new.json') }), false);
  assert.equal(canWrite({ ...list, active: '001' }, { kind: 'delete', target: builtin }), false);
  const readonly = { ...list, zipStorage: 'read_only' };
  assert.ok(canWrite(readonly, enable));
  assert.ok(canWrite(readonly, { kind: 'delete', target: json }));
  assert.equal(canWrite(readonly, remove), false);
  assert.equal(canWrite(readonly, update), false);
  assert.equal(canWrite({ ...list, zipStorage: 'unavailable' }, enable), false);
});

test('Upload review is distinct from a write, and is scoped to the correct theme type', () => {
  const ask = { requires_confirmation: true, ...review };
  const user = {
    requires_confirmation: true, id: 'Sora', name: 'Sora', revision: null,
    from: '2.4.8', to: '2.4.9', active: false, confirmation: review.confirmation,
  };
  assert.deepEqual(confirmWrite({ kind: 'upload', file }, ask), review);
  assert.equal(readUpdate(user, false).name, 'Sora');
  assert.throws(() => readUpdate(user, true));
  assert.throws(() => readUpdate(ask, false));
  assert.throws(() => confirmWrite({ kind: 'upload', file: new File([], 'blue.json') }, ask));
  assert.throws(() => confirmWrite(update, ask));
  for (const patch of [{ confirmation: '' }, { active: 'yes' }, { to: review.from }, { from: 1 },
    { requires_confirmation: false }, { id: 'default' }, { name: '  ' }, { revision: null }]) {
    assert.throws(() => readUpdate({ ...ask, ...patch }, true));
  }
});

test('Updating a ZIP requires the same activation, revision, version and writable storage', () => {
  for (const active of [true, false]) {
    const view = { ...list, active: active ? zip.id : 'default' };
    const request = { ...update, review: { ...review, active } };
    assert.ok(canWrite(view, request));
    for (const patch of [{ zipStorage: 'unavailable' }, { zipStorage: 'read_only' }, { saved: true },
      { active: active ? 'default' : zip.id }, { themes: [builtin, json] },
      { themes: [builtin, { ...zip, version: '1.0.1' }] },
      { themes: [builtin, { ...zip, revision: '3'.repeat(32) }] }]) {
      assert.equal(canWrite({ ...view, ...patch }, request), false);
    }
  }
});

test('Only a confirmed live update with a fresh revision can replace the stylesheet', () => {
  const activeUpdate = { ...update, review: { ...review, active: true } };
  const settings = { theme_color: 'default', background_url: '' };
  const result = { active: zip.id, extension: 'none', revision: '2'.repeat(32), version: review.to, css: ':root{--primary:#123456}', settings };
  assert.deepEqual(confirmWrite(activeUpdate, result), { active: zip.id, revision: result.revision, extension: 'none', css: result.css, settings });
  assert.throws(() => confirmWrite(update, result));
  assert.throws(() => confirmWrite(activeUpdate, true));
  for (const patch of [{ active: 'other' }, { revision }, { revision: 'x' }, { version: '1.0.3' }, { css: ' ' }]) {
    assert.throws(() => confirmWrite(activeUpdate, { ...result, ...patch }));
  }
});

test('Damaged package deletion is bound to the source, permission and snapshot', () => {
  const item = { id: zip.id, revision, expected, canDelete: true };
  const broken = { ...raw, themes: [builtin], active: null, invalid: [zip.id], invalidPackages: [item] };
  const view = parseAppearances(broken);
  const action = { kind: 'delete', target: view.invalidPackages[0] };
  assert.ok(canWrite(view, action));
  assert.equal(canWrite(list, action), false);
  assert.equal(canWrite(view, remove), false);
  for (const patch of [{ canDelete: false }, { expected: 'c'.repeat(64) }, { revision: '2'.repeat(32) }]) {
    assert.equal(canWrite(parseAppearances({ ...broken, invalidPackages: [{ ...item, ...patch }] }), action), false);
  }
  assert.throws(() => parseAppearances({ ...broken, invalid: [] }));
  assert.throws(() => parseAppearances({ ...broken, invalidPackages: [{ ...item, canDelete: 1 }] }));
  assert.throws(() => parseAppearances({ ...broken, zipStorage: 'read_only' }));
});

test('Invalid 2xx responses cannot authorize a change of styles', () => {
  const result = { active: zip.id, extension: 'none', revision, css: ':root{--primary:#246810}', settings: plain };
  assert.deepEqual(confirmWrite(enable, result), result);
  for (const patch of [{ active: 'other' }, { active: 1 }, { revision: 1 }, { revision: '2'.repeat(32) },
    { revision: undefined }, { extension: 'js' }, { settings: undefined }, { extension: undefined }, { css: undefined }, { css: 42 }, { css: ' ' }]) {
    assert.throws(() => confirmWrite(enable, { ...result, ...patch }));
  }
  assert.throws(() => confirmWrite({ kind: 'activate', target: builtin }, { active: 'default', css: result.css }));
  assert.throws(() => confirmWrite({ kind: 'activate', target: json }, result));
  assert.deepEqual(confirmWrite({ kind: 'activate', target: builtin }, { active: 'default', css: '', extension: 'none', settings: plain }),
    { active: 'default', revision: null, css: '', extension: 'none', settings: plain });
  for (const action of [remove, update]) {
    assert.equal(confirmWrite(action, true), null);
    for (const data of [1, 'true', {}, null, false]) assert.throws(() => confirmWrite(action, data));
  }
});

test('Built-in, JSON and ZIP cards expose separate settings only on the supported API', () => {
  const settings = { theme_color: 'default', background_url: '' };
  const data = { ...raw, themes: raw.themes.map(t => ({ ...t, settings })) };
  Object.assign(data.themes[0], { name: 'Xboard', version: '2.5.1' });
  const current = parseAppearances(data);
  assert.equal(current.themes[0].name, 'Xboard');
  assert.equal(current.themes[0].version, '2.5.1');
  for (const target of current.themes) {
    const action = { kind: 'settings', target, settings, active: target.id === current.active };
    assert.ok(canWrite(current, action));
    assert.equal(canWrite(current, { ...action, active: !action.active }), false);
    assert.equal(canWrite(current, { ...action, target: { ...target, expected: '3'.repeat(64) } }), false);
    assert.equal(canWrite({ ...current, saved: true }, action), false);
    assert.equal(canWrite({ ...list, themes: [] }, action), false);
    assert.ok(canWrite({ ...current, zipStorage: 'read_only' }, action));
    assert.equal(canWrite({ ...current, zipStorage: 'unavailable' }, action), target.kind !== 'zip');
  }
  assert.throws(() => parseAppearances({ ...raw, themes: [{ ...builtin, settings: { ...settings, theme_color: 'html' } }] }));
});

test('An active settings response must match the chosen theme, revision and both fields', () => {
  const settings = { theme_color: 'orange', background_url: 'https://cdn.example.org/a.webp?v=2&mode=light' };
  const action = { kind: 'settings', active: true, target: zip, settings };
  const result = { active: zip.id, extension: 'none', revision, css: ':root{--primary:#246810}', settings };
  assert.deepEqual(confirmWrite(action, result), result);
  for (const patch of [{ active: 'default' }, { revision: '2'.repeat(32) }, { settings: undefined },
    { settings: { ...settings, theme_color: 'green' } }, { settings: { ...settings, background_url: '' } }]) {
    assert.throws(() => confirmWrite(action, { ...result, ...patch }));
  }
  assert.throws(() => confirmWrite(action, true));
  assert.equal(confirmWrite({ ...action, active: false }, true), null);
  assert.throws(() => confirmWrite({ ...action, active: false }, result));
  const target = { ...builtin, settings };
  const builtinResult = { active: 'default', extension: 'none', css: '', settings };
  assert.deepEqual(confirmWrite({ kind: 'activate', target }, builtinResult), { ...builtinResult, revision: null });
  assert.throws(() => confirmWrite({ kind: 'activate', target }, { active: 'default', css: '' }));
  const live = { ...update, review: { ...review, active: true } };
  assert.deepEqual(confirmWrite(live, { ...result, version: review.to, revision: '3'.repeat(32) }),
    { active: zip.id, revision: '3'.repeat(32), extension: 'none', css: result.css, settings });
});

test('Background links accept HTTPS and clearing, without embedded credentials or other schemes', () => {
  for (const url of ['', 'https://cdn.example.org/a.webp', 'https://cdn.example.org/day.jpg?w=1920&lang=zh']) {
    assert.ok(validBackground(url));
  }
  for (const url of ['http://cdn.example.org/night.jpg', 'not a link', '//cdn.example.org/image',
    'https://someone:password@cdn.example.org/file', 'data:image/png;base64,abc', 'https://images.example/a b.jpg']) {
    assert.equal(validBackground(url), false);
  }
});

test('ZIP uploads alone get 90 seconds, including updates', () => {
  assert.equal(writeTimeout(update), 90_000);
  assert.equal(writeTimeout({ kind: 'upload', file }), 90_000);
  for (const action of [enable, remove, { kind: 'activate', target: builtin },
    { kind: 'upload', file: new File([], 'old.json') }]) assert.equal(writeTimeout(action), 30_000);
});

test('A deadline releases the UI and cancels the transport even when a late response arrives', async (t) => {
  t.mock.timers.enable({ apis: ['setTimeout'] });
  const parent = new AbortController();
  let signal, finish;
  const read = withDeadline(12_000, (s) => {
    signal = s;
    return new Promise((resolve) => { finish = resolve; });
  }, parent.signal);
  t.mock.timers.tick(11_999);
  assert.equal(signal.aborted, false);
  t.mock.timers.tick(1);
  await assert.rejects(read, { name: 'TimeoutError' });
  assert.equal(signal.aborted, true);
  finish('old');
  assert.equal(getEventListeners(parent.signal, 'abort').length, 0);
});

test('Cancelling a stale GET and completing a successful POST both detach listeners', async () => {
  const parent = new AbortController();
  const request = withDeadline(12_000, () => new Promise(() => {}), parent.signal);
  parent.abort();
  await assert.rejects(request, { name: 'AbortError' });
  assert.equal(getEventListeners(parent.signal, 'abort').length, 0);
  const valid = new AbortController();
  assert.equal(await withDeadline(90_000, async () => true, valid.signal), true);
  assert.equal(getEventListeners(valid.signal, 'abort').length, 0);
});

const userThemeFields = [{ field_name: 'theme_color' }, { field_name: 'caption', default_value: 'new' }];

test('Switching themes discards a late config even if the transport ignores abort', async () => {
  const late = Promise.withResolvers();
  const editor = createThemeConfigEditor(
    (name) => name === 'Xboard' ? late.promise : Promise.resolve({ theme_color: 'blue' }),
    () => assert.fail('stale or loading form submitted'),
  );
  const old = editor.open('Xboard', userThemeFields);
  const read = old.load();
  const next = editor.open('Sora', userThemeFields);
  assert.equal(old.signal.aborted, true);
  assert.equal(next.save({}), undefined);
  const values = await next.load();
  values.caption = 'edited';
  late.resolve({ theme_color: 'black' });
  await assert.rejects(read, { name: 'AbortError' });
  assert.equal(old.save({}), undefined);
  assert.deepEqual(values, { theme_color: 'blue', caption: 'edited' });
});

test('Closing and reopening the same theme gives each read its own lifetime', async () => {
  const late = Promise.withResolvers();
  let reads = 0;
  const editor = createThemeConfigEditor(
    () => ++reads === 1 ? late.promise : Promise.resolve({ theme_color: 'blue' }),
    () => assert.fail('closed form submitted'),
  );
  const first = editor.open('Sora', userThemeFields);
  const pending = first.load();
  editor.close();
  const next = editor.open('Sora', userThemeFields);
  const values = await next.load();
  late.reject(new Error('old read failed'));
  await assert.rejects(pending, /old read failed/);
  assert.equal(first.signal.aborted, true);
  assert.equal(next.signal.aborted, false);
  assert.equal(values.theme_color, 'blue');
  editor.close();
  assert.equal(next.save(values), undefined);
});

test('User theme writes pin their target and fields, and only that theme waits across remounts', async () => {
  const writing = Promise.withResolvers();
  const reads = [], writes = [];
  const read = async (name) => {
    reads.push(name);
    return { theme_color: 'blue', caption: 'initial' };
  };
  const write = (name, values) => { writes.push({ name, values }); return writing.promise; };
  const editor = createThemeConfigEditor(read, write);
  const session = editor.open('Sora', userThemeFields);
  const values = await session.load();
  values.caption = 'saved';
  values.unrelated = 'skip';
  const saving = session.save(values);
  values.caption = 'mutated';
  assert.equal(session.save(values), undefined);
  editor.close();
  const other = editor.open('Xboard', userThemeFields);
  await other.load();
  const reopened = createThemeConfigEditor(read, write).open('Sora', userThemeFields);
  const loading = reopened.load();
  assert.deepEqual(reads, ['Sora', 'Xboard']);
  assert.deepEqual(writes, [{ name: 'Sora', values: { theme_color: 'blue', caption: 'saved' } }]);
  writing.resolve({});
  await saving;
  await loading;
  assert.deepEqual(reads, ['Sora', 'Xboard', 'Sora']);
  assert.equal(other.signal.aborted, false);
});

test('A failed save releases the theme and a closed waiting dialog never starts its read', async () => {
  const failure = Promise.withResolvers();
  let reads = 0;
  const editor = createThemeConfigEditor(
    async () => { reads++; return { theme_color: 'blue' }; },
    () => failure.promise,
  );
  const first = editor.open('Sora', userThemeFields);
  const pending = first.save(await first.load());
  const waiting = editor.open('Sora', userThemeFields).load();
  editor.close();
  const retry = editor.open('Sora', userThemeFields).load();
  failure.reject(new Error('save failed'));
  await assert.rejects(pending, /save failed/);
  await assert.rejects(waiting, { name: 'AbortError' });
  assert.equal((await retry).theme_color, 'blue');
  assert.equal(reads, 2);
});

test('A delayed save failure belongs to the closed theme and leaves the next editor alone', async () => {
  const writing = Promise.withResolvers();
  const editor = createThemeConfigEditor(async () => ({}), () => writing.promise);
  const sora = editor.open('Sora', userThemeFields);
  const saved = sora.save(await sora.load());
  editor.close();
  const xboard = editor.open('Xboard', userThemeFields);
  const draft = await xboard.load();
  draft.caption = 'editing Xboard';
  writing.reject(new Error('service unavailable'));
  await assert.rejects(saved, /service unavailable/);

  assert.equal(sora.saveTarget(true), 'background');
  assert.equal(sora.name, 'Sora');
  assert.equal(xboard.signal.aborted, false);
  assert.equal(draft.caption, 'editing Xboard');
});

test('Session changes dismiss only the original open editor and suppress background feedback', () => {
  const editor = createThemeConfigEditor(async () => ({}), async () => {});
  const request = editor.open('Sora', userThemeFields);
  assert.equal(request.saveTarget(true), 'dialog');
  assert.equal(request.saveTarget(false), 'close');
  editor.close();
  assert.equal(request.saveTarget(false), 'ignore');
});

test('A write settling after a session change cannot close a replacement dialog', async () => {
  for (const failed of [false, true]) {
    const writing = Promise.withResolvers();
    const editor = createThemeConfigEditor(async () => ({}), () => writing.promise);
    const original = editor.open('Sora', userThemeFields);
    const pending = original.save(await original.load());
    const replacement = editor.open('Xboard', userThemeFields);
    const draft = await replacement.load();
    draft.caption = 'new draft';
    if (failed) {
      writing.reject(new Error('service unavailable'));
      await assert.rejects(pending, /service unavailable/);
    } else {
      writing.resolve({});
      await pending;
    }
    assert.equal(original.saveTarget(false), 'ignore');
    assert.equal(replacement.saveTarget(true), 'dialog');
    assert.equal(draft.caption, 'new draft');
  }
});

const colorRef = { field_name: 'theme_color', select_options: { blue: 'Lake', default: 'Original' } };
const radius = {
  field_name: 'shape', label: 'Corner', field_type: 'select', bind: 'card.radius',
  select_options: { '20px': 'Large', inherit: 'Original', '8px': 'Small' }, default_value: '8px',
};
const menu = { ...radius, field_name: 'menu_shape', bind: 'menu.radius' };
const base = { theme_color: 'blue', background_url: '' };
const dynamic = {
  ...zip, configs: [colorRef, radius, menu], settings: { ...base, custom: { shape: 'inherit', menu_shape: '8px' } },
};
const dynamicList = (target = dynamic) => parseAppearances({ ...raw, themes: [builtin, target] });
const translate = (key, values) => values ? values.label + ' (default)' : key;

test('Aurora offers one glass pair with a localized hint and preserves the other settings', () => {
  const { configs } = JSON.parse(readFileSync(new URL('../../docs/admin-appearances/aurora-settings.json', import.meta.url), 'utf8'));
  const custom = Object.fromEntries(configs.filter(f => f.bind).map(f => [f.field_name, f.default_value]));
  assert.equal(custom.glass_alpha, '0.88');
  assert.equal(custom.glass_blur, '10px');
  const settings = { ...base, custom: { ...custom, glass_alpha: '0.10', glass_blur: 'none' } };
  const view = dynamicList({ ...zip, configs, settings });
  const target = view.themes[1];
  const fields = appearanceFields(target, translate);
  assert.equal(fields.length, 9);
  assert.deepEqual(Object.keys(fields[2].select_options), ['0.10', '0.25', '0.50', '0.60', '0.70', '0.80', '0.88', '1.00']);
  assert.deepEqual(Object.keys(fields[3].select_options), ['none', '6px', '10px', '16px']);
  assert.deepEqual(fields.filter(f => f.hint).map(f => f.hint), ['appearance.glassHint']);
  const draft = formSettings(target, target.settings);
  assert.deepEqual(draft, settings);
  draft.custom.glass_alpha = '1.00';
  assert.equal(formSettings(target, draft).custom.glass_blur, 'none');
  assert.equal(target.settings.custom.glass_alpha, '0.10');
  const reset_fields = fields.map(f => f.field_name);
  const update = readUpdate({ ...review, requires_confirmation: true, reset_fields }, true);
  assert.equal(reviewFields(view, update, translate).length, fields.length);
});

test('Aurora keeps the original nine fields and publishes only the five script settings, including false', () => {
  const read = file => JSON.parse(readFileSync(new URL('../../docs/admin-appearances/' + file, import.meta.url), 'utf8')).configs;
  const configs = [...read('aurora-settings.json'), ...read('aurora-controls/config.json')];
  const custom = Object.fromEntries(configs.filter(f => f.bind).map(f => [f.field_name, f.default_value]));
  const target = dynamicList({ ...zip, configs, extension: 'js', settings: { ...base, custom } }).themes[1];
  const fields = appearanceFields(target, translate);
  assert.equal(fields.length, 14);
  assert.equal(fields[9].group, '动画效果');
  assert.deepEqual(fields.slice(9).map(f => f.field_type), ['switch', 'switch', 'select', 'select', 'select']);
  assert.ok(fields.slice(-3).every(f => f.enabled_by === 'rain_enabled'));
  assert.deepEqual(Object.keys(fields[11].select_options), ['0.50', '0.75', '1.00', '1.25', '1.50', '2.00']);
  for (const field of fields.slice(-2)) {
    assert.deepEqual(Object.keys(field.select_options), ['0.25', '0.50', '0.75', '1.00', '1.50', '2.00']);
  }
  const draft = formSettings(target, target.settings);
  Object.assign(draft.custom, { rain_enabled: false, rain_size: '1.25', rain_speed: '0.25' });
  const settings = formSettings(target, draft);
  const result = { active: zip.id, extension: 'js', revision, css: 'x{}', settings };
  const action = { kind: 'settings', target, active: true, settings };
  assert.deepEqual(confirmWrite(action, result).settings, {
    ...base, script: { rain_enabled: false, flight_enabled: true, rain_size: '1.25', rain_density: '1.00', rain_speed: '0.25' },
  });
  assert.equal(target.settings.custom.rain_enabled, true);
  assert.throws(() => confirmWrite(action, { ...result, settings: target.settings }));
  for (const value of [0, 'false', null, undefined]) {
    draft.custom.rain_enabled = value;
    assert.throws(() => formSettings(target, draft));
    assert.throws(() => dynamicList({ ...target, settings: draft }));
  }
});

test('Script options use the module namespace and only depend on earlier switches', () => {
  const toggle = { field_name: 'show', field_type: 'switch', label: 'Show', bind: 'script.enabled', default_value: false };
  const select = { field_name: 'rate', field_type: 'select', label: 'Rate', bind: 'script.speed', enabled_by: 'show',
    default_value: 'auto', select_options: { auto: 'Auto', '0.50': 'Slow' } };
  const settings = { theme_color: 'default', background_url: '', custom: { show: false, rate: 'auto' } };
  const card = { ...zip, extension: 'both', configs: [toggle, select], settings };
  const target = dynamicList(card).themes[1];
  const result = confirmWrite({ ...enable, target }, { active: zip.id, extension: 'both', revision, css: 'x{}', settings });
  assert.deepEqual(result.settings.script, { enabled: false, speed: 'auto' });
  for (const extension of ['none', 'css']) assert.throws(() => dynamicList({ ...card, extension }));
  for (const patch of [{ bind: 'script.' }, { bind: 'script.constructor' }, { bind: 'script.a.b' }, { bind: 'card.radius' },
    { group: '<b>' }, { select_options: {} }, { enabled_by: 'show' }, { default_value: 'false' }]) {
    assert.throws(() => dynamicList({ ...card, configs: [{ ...toggle, ...patch }, select] }));
  }
  for (const patch of [{ bind: toggle.bind }, { enabled_by: 'missing' }, { default_value: false },
    { select_options: { auto: 'Auto', 1: 'Slow' } }, { select_options: { auto: 'Auto', constructor: 'X' } }]) {
    assert.throws(() => dynamicList({ ...card, configs: [toggle, { ...select, ...patch }] }));
  }
  assert.throws(() => dynamicList({ ...card, configs: [select, toggle] }));
});

test('The form and upgrade review both accept 32 fields, with 16 choices per select', () => {
  const make = (count, limit) => {
    const configs = Array.from({ length: count }, (_, i) => ({
      field_name: 'key' + i, field_type: 'switch', label: 'Entry ' + i, bind: 'script.flag' + i, default_value: false,
    }));
    const select_options = Object.fromEntries(Array.from({ length: limit }, (_, i) => ['opt' + i, 'Option ' + i]));
    configs[0] = { ...configs[0], field_type: 'select', default_value: 'opt0', select_options };
    const custom = Object.fromEntries(configs.map(f => [f.field_name, f.default_value]));
    return dynamicList({ ...zip, extension: 'js', configs, settings: { theme_color: 'default', background_url: '', custom } });
  };
  const view = make(32, 16);
  const reset_fields = view.themes[1].configs.map(f => f.field_name);
  const update = readUpdate({ ...review, from_extension: 'js', requires_confirmation: true, reset_fields }, true);
  assert.equal(reviewFields(view, update, translate).length, 32);
  assert.throws(() => make(33, 16));
  assert.throws(() => make(32, 17));
});

test('Independent glass controls still load, but mixed shared and per-surface bindings are invalid', () => {
  const { configs } = JSON.parse(readFileSync(new URL('../../docs/admin-appearances/aurora-settings.json', import.meta.url), 'utf8'));
  const [, , alpha, blur] = configs;
  const separate = ['sidebar', 'card'].flatMap(part => [
    { ...alpha, field_name: part + '_alpha', bind: part + '.opacity', select_options: { inherit: 'Theme', ...alpha.select_options } },
    { ...blur, field_name: part + '_blur', bind: part + '.blur' },
  ]);
  const list = fields => dynamicList({ ...zip, configs: fields, settings: { ...base, custom:
    Object.fromEntries(fields.filter(f => f.bind).map(f => [f.field_name, f.default_value])) } });
  const legacy = list([...configs.slice(0, 2), ...separate, ...configs.slice(4)]);
  const fields = appearanceFields(legacy.themes[1], translate);
  assert.equal(fields.length, 11);
  assert.ok(!fields.some(f => f.hint));
  const reset_fields = separate.map(f => f.field_name);
  const update = readUpdate({ ...review, requires_confirmation: true, reset_fields }, true);
  assert.equal(reviewFields(legacy, update, translate).length, 4);
  for (const old of separate) {
    for (const shared of [alpha, blur]) {
      assert.throws(() => list([shared, old]));
      assert.throws(() => list([old, shared]));
    }
  }
});

test('Fields preserve declared order, distinguish the default from inherit, and omit style metadata', () => {
  const target = dynamicList().themes[1];
  const fields = appearanceFields(target, translate);
  assert.deepEqual(fields.map(f => f.field_name), ['theme_color', 'shape', 'menu_shape']);
  assert.deepEqual(Object.keys(fields[0].select_options), ['blue', 'default']);
  assert.deepEqual(Object.keys(fields[1].select_options), ['20px', 'inherit', '8px']);
  assert.equal(fields[1].select_options.inherit, 'Original');
  assert.equal(fields[1].select_options['8px'], 'Small (default)');
  assert.ok(fields.every(f => f.field_type === 'select' && !('bind' in f)));
  assert.deepEqual(appearanceFields(zip, translate).map(f => f.field_type), ['select', 'input']);
  assert.equal(hasBackground(target), false);
  const swapped = dynamicList({ ...dynamic, configs: [
    { ...colorRef, select_options: { default: 'Original', blue: 'Lake' } },
    { ...radius, select_options: { inherit: 'Original', '8px': 'Small', '20px': 'Large' } }, menu,
  ] });
  const changed = appearanceFields(swapped.themes[1], translate);
  assert.deepEqual(Object.keys(changed[0].select_options), ['default', 'blue']);
  assert.deepEqual(Object.keys(changed[1].select_options), ['inherit', '8px', '20px']);
});

test('Malformed declarations cannot silently become editable legacy forms', () => {
  const other = patch => [colorRef, { ...radius, ...patch }, menu];
  for (const configs of [null, [], {}, [radius, radius], [radius, { ...menu, bind: radius.bind }],
    other({ field_type: 'input' }), other({ field_name: 'constructor' }), other({ bind: 'custom.css' }),
    other({ label: '<a>' }), other({ select_options: ['8px'] }), other({ default_value: '10px' }),
    other({ extra: true }), other({ select_options: { '8px': 'Same', inherit: 'Same' } }),
    [{ ...colorRef, select_options: { blue: 'Lake', green: 'Forest' } }, radius, menu],
    [{ ...colorRef, select_options: { blue: 'Lake', default: '<a>' } }, radius, menu],
    [colorRef, radius, menu, { field_name: 'background_url', default_value: '' }]]) {
    assert.throws(() => dynamicList({ ...dynamic, configs }));
  }
  assert.throws(() => dynamicList({ ...dynamic, settings: undefined }));
  assert.throws(() => dynamicList({ ...json, configs: [colorRef], settings: base }));
  assert.throws(() => dynamicList({ ...zip, settings: dynamic.settings }));
  for (const patch of [{ custom: null }, { theme_color: 'green' }, { background_url: 'https://example.org' },
    { custom: ['inherit'] }, { custom: { shape: '8px' } }, { custom: { ...dynamic.settings.custom, extra: '8px' } },
    { custom: { ...dynamic.settings.custom, shape: '12px' } }]) {
    assert.throws(() => dynamicList({ ...dynamic, settings: { ...dynamic.settings, ...patch } }));
  }
});

test('Drafts and payloads are detached, whitelist fields and retain explicit empty objects', () => {
  const target = dynamicList().themes[1];
  const draft = formSettings(target, target.settings);
  draft.custom.shape = '20px';
  draft.custom.unknown = '8px';
  draft.background_url = 'https://ignored.example.org';
  const payload = formSettings(target, draft);
  assert.deepEqual(target.settings, dynamic.settings);
  draft.custom.shape = 'inherit';
  assert.deepEqual(payload, { ...base, custom: { shape: '20px', menu_shape: '8px' } });
  const system = dynamicList({ ...zip, configs: [colorRef], settings: { ...base, custom: {} } }).themes[1];
  assert.deepEqual(formSettings(system, draft), { ...base, custom: {} });
  assert.throws(() => dynamicList({ ...system, settings: base }));
  assert.deepEqual(formSettings(zip, draft), { ...base, background_url: draft.background_url });
});

test('Dynamic save and activation require a full matching form; the runtime receives only base settings', () => {
  const result = { active: zip.id, extension: 'none', revision, css: 'x{}', settings: { ...base, custom: { menu_shape: '8px', shape: 'inherit' } } };
  for (const action of [{ ...enable, target: dynamic }, { kind: 'settings', target: dynamic, active: true, settings: dynamic.settings }]) {
    assert.deepEqual(confirmWrite(action, result), { active: zip.id, revision, extension: 'none', css: 'x{}', settings: base });
    for (const custom of [undefined, { shape: 'inherit' }, { ...result.settings.custom, shape: '20px' }]) {
      assert.throws(() => confirmWrite(action, { ...result, settings: { ...base, custom } }));
    }
  }
});

test('Review requires an explicit, unambiguous reset list owned by the installed ZIP', () => {
  const data = { ...review, requires_confirmation: true };
  for (const reset_fields of [null, undefined, {}, [1], ['id'], ['.x'], ['shape', 'shape'], Array.from({ length: 33 }, (_, i) => 'a'+i)]) {
    assert.throws(() => readUpdate({ ...data, reset_fields }, true));
  }
  const reset = readUpdate({ ...data, reset_fields: ['shape', 'menu_shape', 'theme_color'] }, true);
  const view = dynamicList();
  assert.deepEqual(reviewFields(view, reset, translate), ['Corner (shape)', 'Corner (menu_shape)', 'appearance.color']);
  assert.equal(reviewFields(list, reset, translate), null);
  assert.equal(reviewFields(view, { ...reset, reset_fields: ['background_url'] }, translate), null);
  assert.deepEqual(reviewFields(list, { ...reset, reset_fields: ['background_url'] }, translate), ['appearance.background']);
  for (const patch of [{ from: '0.9.0' }, { active: true }, { revision: 'c'.repeat(32) }, { id: 'else' }]) {
    assert.equal(reviewFields(view, { ...reset, ...patch }, translate), null);
  }
  assert.equal(canWrite(view, { ...update, review: { ...reset, reset_fields: ['missing'] } }), false);
  const userReview = readUpdate({ ...data, name: 'Sora', id: 'Sora', revision: null, reset_fields: ['shape'] }, false);
  assert.equal(userReview.reset_fields, undefined);
});

test('A live ZIP update must return both runtime settings independently of old or new declarations', () => {
  const action = { ...update, review: { ...review, active: true } };
  const response = { active: zip.id, extension: 'none', revision: '2'.repeat(32), css: 'x{}', version: review.to };
  for (const settings of [null, undefined, {}, { theme_color: 'default' }, { background_url: '' },
    { ...base, theme_color: null }, { ...base, background_url: null }, { ...base, theme_color: 'red' },
    { ...base, background_url: 'http://example.org' }]) {
    assert.throws(() => confirmWrite(action, { ...response, settings }));
  }
  for (const background_url of ['', 'https://example.org/image.webp']) {
    const settings = { ...base, background_url };
    assert.deepEqual(confirmWrite(action, { ...response, settings }), { active: zip.id, revision: response.revision, extension: 'none', css: 'x{}', settings });
  }
});

test('Document identity distinguishes static revisions and rejects malformed or incomplete metadata', () => {
  const current = { id: 'aurora', revision, extension: 'none' };
  for (const value of [current, { ...current, extension: 'js' }, { id: 'default', revision: null, extension: 'none' },
    { id: '001', revision: null, extension: 'none' }]) assert.deepEqual(readDescriptor(value), value);
  for (const patch of [{ id: 'default' }, { revision: 'old' }, { extension: 'script' }, { extension: undefined },
    { extension: 'js', revision: null }, { revision: undefined }, { url: '/other.js' }]) {
    assert.equal(readDescriptor({ ...current, ...patch }), null);
  }
  assert.equal(sameAppearance(current, { ...current, revision: '2'.repeat(32) }), false);
  assert.equal(applicationMode(null, current, false, true), 'manual');
});

test('A script change needs a new document. Only the submitting context can request automatic navigation', () => {
  for (const extension of ['none', 'css', 'js', 'both']) {
    const before = { id: 'aurora', revision, extension };
    assert.equal(applicationMode(before, before, false, true), 'apply');
    for (const type of ['none', 'css', 'js', 'both']) {
      const target = { ...before, revision: '3'.repeat(32), extension: type };
      const js = [extension, type].some(value => value === 'js' || value === 'both');
      assert.equal(applicationMode(before, target, false, true), js ? 'reload' : 'apply');
      assert.equal(applicationMode(before, target, false, false), js ? 'manual' : 'apply');
      assert.equal(applicationMode(before, target, true, true), 'forced');
    }
  }
});
