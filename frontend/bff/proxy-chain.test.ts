// @vitest-environment node
/**
 * End-to-end proxy chain over real TCP sockets:
 *
 *   visitor (127.0.0.9) -> edge reverse proxy (127.0.0.1) -> BFF (trusts 127.0.0.1) -> "Laravel"
 *
 * The visitor uses its own loopback address (127.0.0.9) so that the socket
 * peers differ exactly as they would in production. "Laravel" is a recorder:
 * the real Laravel trusts forwarding headers only from 127.0.0.1 and ::1
 * (bootstrap/app.php), which is the address the BFF connects from here.
 */
import { serve } from '@hono/node-server';
import { http, passthrough } from 'msw';
import { createServer, request, type IncomingHttpHeaders, type Server } from 'node:http';
import type { AddressInfo } from 'node:net';
import { createBffApp } from './app';
import { parseTrustedProxies } from './client-ip';
import type { BffConfig } from './config';
import { MemorySessionStore } from './session-store';
import { server as msw } from '../src/test/server';

const VISITOR = '127.0.0.9';
const SPOOFED = '203.0.113.7';

interface Seen {
  forwardedFor: string | undefined;
  peer: string | undefined;
}

function listen(server: Server): Promise<number> {
  return new Promise((resolve, reject) => {
    server.once('error', reject);
    server.listen(0, '127.0.0.1', () => resolve((server.address() as AddressInfo).port));
  });
}

function get(port: number, path: string, headers: Record<string, string>, localAddress: string) {
  return new Promise<number>((resolve, reject) => {
    const req = request({ host: '127.0.0.1', port, path, headers, localAddress }, (res) => {
      res.resume();
      res.on('end', () => resolve(res.statusCode ?? 0));
    });
    req.on('error', reject);
    req.end();
  });
}

/** A reverse proxy in front of the BFF. `overwrite` = nginx `$remote_addr`; otherwise appends (`$proxy_add_x_forwarded_for`). */
function edgeProxy(bffPort: number, mode: 'overwrite' | 'append'): Server {
  return createServer((req, res) => {
    const peer = req.socket.remoteAddress ?? '';
    const incoming = req.headers['x-forwarded-for'];
    const headers: IncomingHttpHeaders = { ...req.headers };
    headers['x-forwarded-for'] =
      mode === 'overwrite' || !incoming ? peer : `${Array.isArray(incoming) ? incoming.join(', ') : incoming}, ${peer}`;
    const upstream = request({ host: '127.0.0.1', port: bffPort, path: req.url, method: req.method, headers }, (up) => {
      res.writeHead(up.statusCode ?? 502, up.headers);
      up.pipe(res);
    });
    upstream.on('error', () => res.writeHead(502).end());
    req.pipe(upstream);
  });
}

async function canBindVisitorAddress(): Promise<boolean> {
  const probe = createServer();
  try {
    await new Promise<void>((resolve, reject) => {
      probe.once('error', reject);
      probe.listen(0, VISITOR, () => resolve());
    });
    return true;
  } catch {
    return false; // e.g. macOS, where only 127.0.0.1 is configured on lo0
  } finally {
    probe.close();
  }
}

const supported = await canBindVisitorAddress();

describe.skipIf(!supported)('proxy chain over real sockets', () => {
  const seen: Seen[] = [];
  const servers: Server[] = [];
  let edgeOverwritePort = 0;
  let edgeAppendPort = 0;
  let bffPort = 0;

  beforeAll(async () => {
    const laravel = createServer((req, res) => {
      const xff = req.headers['x-forwarded-for'];
      seen.push({ forwardedFor: Array.isArray(xff) ? xff.join(', ') : xff, peer: req.socket.remoteAddress });
      res.writeHead(200, { 'content-type': 'application/json' });
      res.end(JSON.stringify({ data: { faqs: [] }, status: true, error: null, statusCode: 200 }));
    });
    const laravelPort = await listen(laravel);
    servers.push(laravel);

    const config: BffConfig = {
      host: '127.0.0.1',
      apiOrigin: `http://127.0.0.1:${laravelPort}`,
      port: 0,
      allowedOrigins: ['https://web.example.test'],
      insecureDevCookies: false,
      sessionIdleSeconds: 3600,
      sessionMaxSeconds: 7200,
      upstreamTimeoutMs: 5000,
      maxBodyBytes: 1024,
      trustedProxies: parseTrustedProxies('127.0.0.1,::1', { requireInternal: true }),
      redisUrl: null,
      reverb: null,
    };
    const app = createBffApp({ config, store: new MemorySessionStore() });
    const bff = await new Promise<Server>((resolve) => {
      const s = serve({ fetch: app.fetch, port: 0, hostname: '127.0.0.1' }, () => resolve(s as Server));
    });
    bffPort = (bff.address() as AddressInfo).port;
    servers.push(bff);

    const overwrite = edgeProxy(bffPort, 'overwrite');
    edgeOverwritePort = await listen(overwrite);
    const append = edgeProxy(bffPort, 'append');
    edgeAppendPort = await listen(append);
    servers.push(overwrite, append);
  });

  afterAll(async () => {
    await Promise.all(servers.map((s) => new Promise((r) => s.close(r))));
  });

  beforeEach(() => {
    seen.length = 0;
    // MSW fails any unhandled request. Let through only the loopback servers
    // this file starts; anything else would still fail the test.
    msw.use(http.all(/^http:\/\/127\.0\.0\.1:\d+\//, () => passthrough()));
  });

  const path = '/api/v1/customer/content/faqs';

  it('visitor -> overwriting edge -> BFF: Laravel sees the visitor, from the BFF on loopback', async () => {
    expect(await get(edgeOverwritePort, path, {}, VISITOR)).toBe(200);
    expect(seen).toEqual([{ forwardedFor: VISITOR, peer: '127.0.0.1' }]);
  });

  it('a spoofed header through the overwriting edge is discarded', async () => {
    await get(edgeOverwritePort, path, { 'x-forwarded-for': SPOOFED }, VISITOR);
    expect(seen[0]?.forwardedFor).toBe(VISITOR);
  });

  it('a spoofed header through an appending edge is skipped (rightmost untrusted hop)', async () => {
    await get(edgeAppendPort, path, { 'x-forwarded-for': `${SPOOFED}, 127.0.0.1` }, VISITOR);
    expect(seen[0]?.forwardedFor).toBe(VISITOR);
  });

  it('a visitor reaching the BFF port directly cannot choose its IP', async () => {
    await get(bffPort, path, { 'x-forwarded-for': SPOOFED }, VISITOR);
    expect(seen[0]?.forwardedFor).toBe(VISITOR);
  });

  it('distinct visitors reach Laravel as distinct IPs (separate rate-limit buckets)', async () => {
    await get(edgeOverwritePort, path, {}, VISITOR);
    await get(edgeOverwritePort, path, {}, '127.0.0.10');
    expect(seen.map((s) => s.forwardedFor)).toEqual([VISITOR, '127.0.0.10']);
  });
});
