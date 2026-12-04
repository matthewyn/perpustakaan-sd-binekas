import { test } from 'node:test';
import assert from 'node:assert/strict';
import { RequestBarrier } from '../integration/support/overlap-proxy.js';

test('overlap barrier releases two RPC attempts together and records both upstream attempts', async () => {
  const barrier = new RequestBarrier();
  barrier.arm('library_borrow', { p_user_id: 1 });
  const first = barrier.wait();
  assert.equal(barrier.evidence().released, false);
  assert.equal(barrier.evidence().started, 0);
  const second = barrier.wait();
  assert.deepEqual(await Promise.all([first, second]), [true, true]);
  barrier.start(); barrier.start();
  barrier.finish(200); barrier.finish(200);
  assert.deepEqual(barrier.evidence(), {
    rpc: 'library_borrow', filters: { p_user_id: 1 }, expected: 2, arrived: 2,
    released: true, timedOut: false, aborted: false, started: 2, completed: 2,
    peakInFlight: 2, upstreamStatuses: [200, 200],
  });
});

test('overlap matching excludes reads, other RPCs and records outside the fixture', () => {
  const barrier = new RequestBarrier();
  barrier.arm('library_return', { p_loan_id: 1 });
  const url = new URL('http://127.0.0.1/rest/v1/rpc/library_return');
  assert.equal(barrier.matches('POST', url, { p_loan_id: 1 }), true);
  assert.equal(barrier.matches('GET', url, { p_loan_id: 1 }), false);
  assert.equal(barrier.matches('POST', url, { p_loan_id: 2 }), false);
  assert.equal(barrier.matches('POST', new URL('http://127.0.0.1/rest/v1/rpc/library_borrow'), { p_loan_id: 1 }), false);
});

test('an aborted barrier cannot be mistaken for a completed overlap', async () => {
  const barrier = new RequestBarrier();
  barrier.arm('library_borrow', { p_book_id: 1 });
  const pending = barrier.wait();
  barrier.disarm();
  assert.equal(await pending, false);
  assert.equal(barrier.evidence().aborted, true);
  assert.equal(barrier.evidence().released, false);
  assert.equal(barrier.evidence().started, 0);
});

test('missing participants time out rather than forwarding a sequential request', async () => {
  const barrier = new RequestBarrier(10);
  barrier.arm('library_borrow', { p_book_id: 1 });
  assert.equal(await barrier.wait(), false);
  assert.equal(barrier.evidence().timedOut, true);
  assert.equal(barrier.evidence().released, false);
  assert.equal(barrier.evidence().started, 0);
});

test('unscoped and fractional-participant barriers are rejected', () => {
  const barrier = new RequestBarrier();
  assert.throws(() => barrier.arm('library_borrow', {}));
  assert.throws(() => barrier.arm('unknown', { p_book_id: 1 }));
  assert.throws(() => barrier.arm('library_borrow', { p_book_id: 1 }, 2.5));
});
