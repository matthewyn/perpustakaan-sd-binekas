import { createServer } from 'node:http';
import { once } from 'node:events';

// Release competing RPC requests together BEFORE forwarding either transaction.
// Waiting for both DB responses would deadlock correctly serialized row locks.
export class RequestBarrier {
  constructor(timeout = 10000) { this.timeout = timeout; }

  arm(rpc, filters, expected = 2) {
    if (this.pending?.length) throw new Error('An overlap barrier is already pending.');
    if (!['library_borrow', 'library_return'].includes(rpc) || !Object.keys(filters).length ||
        !Number.isInteger(expected) || expected < 2 || expected > 4) {
      throw new Error('Race barriers require a scoped library RPC and 2–4 participants.');
    }
    this.pending = [];
    this.state = { rpc, filters, expected, arrived: 0, released: false, timedOut: false, aborted: false,
      started: 0, completed: 0, peakInFlight: 0, upstreamStatuses: [] };
  }

  matches(method, url, payload) {
    return this.state && !this.state.released && !this.state.timedOut && !this.state.aborted && method === 'POST' &&
      url.pathname === `/rest/v1/rpc/${this.state.rpc}` && payload &&
      Object.entries(this.state.filters).every(([key, value]) => payload[key] === value);
  }

  wait() {
    return new Promise(resolve => {
      this.state.arrived++;
      this.pending.push(resolve);
      if (this.pending.length === 1) {
        this.timer = setTimeout(() => { this.state.timedOut = true; this.flush(false); }, this.timeout);
      }
      if (this.state.arrived === this.state.expected) {
        this.state.released = true;
        this.flush(true);
      }
    });
  }

  start() {
    this.state.started++;
    this.state.peakInFlight = Math.max(this.state.peakInFlight, this.state.started - this.state.completed);
  }

  finish(status) { this.state.completed++; this.state.upstreamStatuses.push(status); }

  flush(success) {
    clearTimeout(this.timer);
    for (const resolve of this.pending.splice(0)) resolve(success);
  }

  disarm() {
    if (this.pending?.length) { this.state.aborted = true; this.flush(false); }
  }

  evidence() { return this.state ? structuredClone(this.state) : null; }
}

export async function startOverlapProxy(upstream, key) {
  const barrier = new RequestBarrier();
  const inFlight = new Set();
  const server = createServer((request, response) => {
    const task = forward(request, response).catch(() => {
      if (!response.headersSent) response.writeHead(502, { 'Content-Type': 'application/json' });
      response.end(JSON.stringify({ error: 'QA overlap proxy could not complete the upstream request' }));
    });
    inFlight.add(task);
    task.finally(() => inFlight.delete(task));
  });

  async function forward(request, response) {
    const url = new URL(request.url, 'http://127.0.0.1');
    if (!url.pathname.startsWith('/rest/v1/') || request.headers.apikey !== key || request.headers.authorization !== `Bearer ${key}`) {
      response.writeHead(403).end();
      return;
    }
    const chunks = [];
    for await (const chunk of request) chunks.push(chunk);
    const requestBody = Buffer.concat(chunks);
    let payload;
    try { payload = JSON.parse(requestBody.toString()); } catch { /* Forward unchanged; matching RPCs use JSON. */ }
    const matched = barrier.matches(request.method, url, payload);
    if (matched && !await barrier.wait()) {
      response.writeHead(504, { 'Content-Type': 'application/json' });
      response.end(JSON.stringify({ error: 'QA overlap barrier did not complete' }));
      return;
    }
    const headers = Object.fromEntries(Object.entries(request.headers).filter(([name]) =>
      !['host', 'connection', 'transfer-encoding', 'content-length', 'accept-encoding'].includes(name)));
    let result;
    if (matched) barrier.start();
    try {
      result = await fetch(new URL(url.pathname + url.search, upstream), {
        method: request.method, headers,
        body: ['GET', 'HEAD'].includes(request.method) ? undefined : requestBody,
        redirect: 'error', signal: AbortSignal.timeout(15000),
      });
    } catch (error) {
      if (matched) barrier.finish(null);
      throw error;
    }
    const body = Buffer.from(await result.arrayBuffer());
    const responseHeaders = Object.fromEntries([...result.headers].filter(([name]) =>
      !['content-encoding', 'content-length', 'transfer-encoding', 'connection'].includes(name)));
    if (matched) barrier.finish(result.status);
    if (!response.destroyed) {
      response.writeHead(result.status, responseHeaders);
      response.end(body);
    }
  }

  server.listen(0, '127.0.0.1');
  await once(server, 'listening');
  return {
    origin: `http://127.0.0.1:${server.address().port}`,
    barrier,
    async drain() { while (inFlight.size) await Promise.allSettled([...inFlight]); },
    async close() {
      barrier.disarm();
      await Promise.allSettled([...inFlight]);
      server.closeAllConnections();
      await new Promise(resolve => server.close(resolve));
    },
  };
}
