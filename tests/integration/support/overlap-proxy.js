import { createServer } from 'node:http';
import { once } from 'node:events';

// Delay delivery of real upstream reads, never manufacture successful DB results.
export class ResponseBarrier {
  constructor(timeout = 10000) { this.timeout = timeout; }

  arm(table, filters, expected = 2) {
    if (this.pending?.length) throw new Error('An overlap barrier is already pending.');
    if (!['books', 'transactions'].includes(table) || !Object.keys(filters).length || !Number.isInteger(expected) || expected < 2 || expected > 4) {
      throw new Error('Race barriers require a scoped books/transactions query and 2–4 participants.');
    }
    this.pending = [];
    this.state = { table, filters, expected, arrived: 0, released: false, timedOut: false, aborted: false, upstreamStatuses: [], rowCounts: [], availableValues: [] };
  }

  matches(method, url) {
    return this.state && !this.state.released && !this.state.timedOut && !this.state.aborted && method === 'GET' &&
      url.pathname === `/rest/v1/${this.state.table}` &&
      Object.entries(this.state.filters).every(([key, value]) => url.searchParams.get(key) === value);
  }

  hold(status, body, send) {
    return new Promise(resolve => {
      this.state.arrived++;
      this.state.upstreamStatuses.push(status);
      let rows;
      try { rows = JSON.parse(body.toString()); } catch { /* Evidence records an invalid upstream response. */ }
      this.state.rowCounts.push(Array.isArray(rows) ? rows.length : null);
      this.state.availableValues.push(Array.isArray(rows) ? rows[0]?.available ?? null : null);
      this.pending.push({ send, resolve });
      if (this.pending.length === 1) {
        this.timer = setTimeout(() => {
          this.state.timedOut = true;
          this.flush(false);
        }, this.timeout);
      }
      if (this.state.arrived === this.state.expected) {
        this.state.released = true;
        this.flush(true);
      }
    });
  }

  flush(success) {
    clearTimeout(this.timer);
    for (const item of this.pending.splice(0)) {
      try { item.send(success); } finally { item.resolve(); }
    }
  }

  disarm() {
    if (this.pending?.length) {
      this.state.aborted = true;
      this.flush(false);
    }
  }

  evidence() { return this.state ? structuredClone(this.state) : null; }
}

export async function startOverlapProxy(upstream, key) {
  const barrier = new ResponseBarrier();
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
    const headers = Object.fromEntries(Object.entries(request.headers).filter(([name]) =>
      !['host', 'connection', 'transfer-encoding', 'content-length', 'accept-encoding'].includes(name)));
    const result = await fetch(new URL(url.pathname + url.search, upstream), {
      method: request.method, headers,
      body: ['GET', 'HEAD'].includes(request.method) ? undefined : Buffer.concat(chunks),
      redirect: 'error', signal: AbortSignal.timeout(15000),
    });
    const body = Buffer.from(await result.arrayBuffer());
    const responseHeaders = Object.fromEntries([...result.headers].filter(([name]) =>
      !['content-encoding', 'content-length', 'transfer-encoding', 'connection'].includes(name)));
    const send = success => {
      if (response.destroyed) return;
      if (!success) {
        response.writeHead(504, { 'Content-Type': 'application/json' });
        response.end(JSON.stringify({ error: 'QA overlap barrier did not complete' }));
      } else {
        response.writeHead(result.status, responseHeaders);
        response.end(body);
      }
    };
    if (barrier.matches(request.method, url)) await barrier.hold(result.status, body, send);
    else send(true);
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
