import { test } from 'node:test';
import assert from 'node:assert/strict';
import { ResponseBarrier } from '../integration/support/overlap-proxy.js';

test('overlap barrier holds the first real response until a second participant arrives', async () => {
  const barrier = new ResponseBarrier();
  barrier.arm('books', { id: 'eq.1' });
  const sent = [];
  const payload = Buffer.from(JSON.stringify([{ id: 1, available: 1 }]));
  const first = barrier.hold(200, payload, allowed => sent.push(['first', allowed]));
  assert.deepEqual(sent, []);
  assert.equal(barrier.evidence().released, false);
  const second = barrier.hold(200, payload, allowed => sent.push(['second', allowed]));
  await Promise.all([first, second]);
  assert.deepEqual(sent, [['first', true], ['second', true]]);
  assert.deepEqual(barrier.evidence().availableValues, [1, 1]);
  assert.equal(barrier.evidence().released, true);
  assert.equal(barrier.evidence().timedOut, false);
});

test('overlap matching excludes writes and records outside the scoped fixture query', () => {
  const barrier = new ResponseBarrier();
  barrier.arm('transactions', { user_id: 'eq.1', status: 'eq.active' });
  const url = new URL('http://127.0.0.1/rest/v1/transactions?user_id=eq.1&status=eq.active');
  assert.equal(barrier.matches('GET', url), true);
  assert.equal(barrier.matches('POST', url), false);
  assert.equal(barrier.matches('GET', new URL('http://127.0.0.1/rest/v1/transactions?user_id=eq.2&status=eq.active')), false);
});

test('an aborted barrier cannot be mistaken for a completed overlap', async () => {
  const barrier = new ResponseBarrier();
  barrier.arm('books', { id: 'eq.1' });
  let sent;
  const pending = barrier.hold(200, Buffer.from('[]'), allowed => { sent = allowed; });
  barrier.disarm();
  await pending;
  assert.equal(sent, false);
  assert.equal(barrier.evidence().aborted, true);
  assert.equal(barrier.evidence().released, false);
});

test('missing participants time out as harness failures rather than successful race coverage', async () => {
  const barrier = new ResponseBarrier(10);
  barrier.arm('books', { id: 'eq.1' });
  let sent;
  await barrier.hold(200, Buffer.from('[]'), allowed => { sent = allowed; });
  assert.equal(sent, false);
  assert.equal(barrier.evidence().timedOut, true);
  assert.equal(barrier.evidence().released, false);
});

test('unscoped and fractional-participant barriers are rejected', () => {
  const barrier = new ResponseBarrier();
  assert.throws(() => barrier.arm('books', {}));
  assert.throws(() => barrier.arm('users', { id: 'eq.1' }));
  assert.throws(() => barrier.arm('books', { id: 'eq.1' }, 2.5));
});
