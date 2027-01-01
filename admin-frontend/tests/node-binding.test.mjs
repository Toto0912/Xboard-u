import test from 'node:test';
import assert from 'node:assert/strict';
import {
  bindingChangeCount, bindingOnlyEdit, bindingSnapshot, blocksBinding, changesBinding, positiveId, waitForMigration,
} from '../src/lib/nodeBinding.ts';

test('only a change to an existing binding needs confirmation', () => {
  for (const empty of [null, undefined, '', 'none', 0, -1, '1.5', '1x', true, Number.MAX_SAFE_INTEGER + 1]) {
    assert.equal(positiveId(empty), null);
    assert.equal(changesBinding(empty, 1), false);
  }
  assert.equal(changesBinding(1, '1'), false);
  assert.equal(changesBinding(' 01 ', 1), false);
  assert.equal(changesBinding(1, 2), true);
  assert.equal(changesBinding('2', null), true);
});

test('batch counts only selected rows on the current page and does not shrink the submission', () => {
  const page = [{ id: 1, machine_id: '1' }, { id: 2, machine_id: 2 }, { id: 3, machine_id: null }];
  const selected = Object.freeze([1, 2, 3]);
  assert.equal(bindingChangeCount(page, selected, 2), 1);
  assert.equal(bindingChangeCount(page, selected, null), 2);
  assert.equal(bindingChangeCount(page, [2, 3], 2), 0);
  assert.equal(bindingChangeCount(page.slice(1), selected, 2), 0);
  assert.equal(bindingChangeCount(page, [], null), 0);
});

test('disabled targets only block incoming active nodes, including an initial assignment', () => {
  const stopped = { id: 2, is_active: false };
  const current = { id: 1, machine_id: '2', enabled: true };
  const moving = { id: 2, machine_id: 1, enabled: true };
  const staged = { ...moving, enabled: false };
  assert.equal(blocksBinding(stopped, [current, staged]), false);
  assert.equal(blocksBinding(stopped, [current, moving]), true);
  assert.equal(blocksBinding(stopped, [{ ...moving, machine_id: null }]), true);
  assert.equal(blocksBinding(null, [current]), false);
  assert.equal(blocksBinding({ id: 1, is_active: true, last_seen_at: null }, [current]), false);
});

test('binding-only edits protect enabled state without sending stale configuration', () => {
  const node = { id: 1, machine_id: '3', enabled: true };
  const initial = { port: '443', groups: [1], enabled: true, protocol: { tls: 1 }, transferDirty: false };
  assert.equal(bindingOnlyEdit(3, 4, initial, structuredClone(initial)), true);
  assert.equal(bindingOnlyEdit(3, null, initial, initial), true);
  assert.equal(bindingOnlyEdit(null, 4, initial, initial), true);
  assert.equal(bindingOnlyEdit(3, 3, initial, initial), false);
  for (const change of [{ port: '8443' }, { enabled: false }, { protocol: { tls: 2 } },
    { groups: [1, 2] }, { transferDirty: true }]) {
    assert.equal(bindingOnlyEdit(3, 4, initial, { ...initial, ...change }), false);
  }
  const guard = bindingSnapshot([node, { id: 2, machine_id: null, enabled: false }]);
  node.enabled = false;
  assert.deepEqual(guard, { original_bindings: { 1: 3, 2: null }, original_enabled: { 1: true, 2: false } });
  assert.equal(bindingSnapshot([node], 'revision').original_revision, 'revision');
});

const op = '0a4bd5a7cd5e46b3af11c2dc736de778';
const status = (state, unconfirmed) => ({ request_id: op, state, unconfirmed });

test('one operation covers the batch and only a complete, matching receipt allows save', async () => {
  const calls = [];
  const result = await waitForMigration([1, 2], new AbortController().signal, async (id) => {
    calls.push(id);
    return id ? status('confirmed', []) : status('waiting', [2]);
  });
  assert.deepEqual(calls, [undefined, op]);
  assert.deepEqual(result, { id: op, missing: [] });
});

test('failed, stale and malformed responses cannot authorize an automatic change', async () => {
  for (const bad of [
    status('confirmed', [1]), status('waiting', []), status('wrong', [1]),
    status('waiting', [3]), status('waiting', [1, 1]), null,
    { ...status('confirmed', []), request_id: '' },
  ]) {
    assert.deepEqual(await waitForMigration([1, 2], new AbortController().signal, async () => bad),
      { missing: [1, 2] });
  }
  const result = await waitForMigration([1, 2], new AbortController().signal, async (id) =>
    id ? { ...status('confirmed', []), request_id: 'f'.repeat(32) } : status('waiting', [2]));
  assert.deepEqual(result, { missing: [2] });
  assert.deepEqual(await waitForMigration([1, 2], new AbortController().signal,
    async () => status('unconfirmed', [1])), { missing: [1] });
});

test('close, route or source change cancels the original attempt including a late success', async () => {
  const controller = new AbortController();
  let finish;
  const pending = waitForMigration([1], controller.signal, async () => new Promise((resolve) => {
    finish = resolve;
  }));
  controller.abort();
  finish(status('confirmed', []));
  await assert.rejects(pending, { name: 'AbortError' });
  const second = new AbortController();
  let tries = 0;
  const polling = waitForMigration([1], second.signal, async () => {
    tries++;
    return status('waiting', [1]);
  });
  await new Promise((resolve) => setImmediate(resolve));
  second.abort();
  await assert.rejects(polling, { name: 'AbortError' });
  assert.equal(tries, 1);
});

test('dispatch, pending nodes and a stalled status request share one 3 second timeout', async (t) => {
  t.mock.timers.enable({ apis: ['setTimeout'] });
  let attempts = 0;
  const result = waitForMigration([1, 2, 3], new AbortController().signal, (id, signal) => {
    attempts++;
    if (!id) return Promise.resolve(status('waiting', [3]));
    return new Promise((_, reject) => signal.addEventListener('abort', () => reject(signal.reason)));
  });
  await new Promise((resolve) => setImmediate(resolve));
  t.mock.timers.tick(120);
  await new Promise((resolve) => setImmediate(resolve));
  assert.equal(attempts, 2);
  t.mock.timers.tick(2880);
  assert.deepEqual(await result, { missing: [3] });
  assert.equal(attempts, 2);
});
