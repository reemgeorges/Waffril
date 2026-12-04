// @vitest-environment node
import { createBffApp } from './app';
import { parseTrustedProxies } from './client-ip';
import type { BffConfig } from './config';
import { loadConfig } from './config';
import { MemorySessionStore } from './session-store';

const ORIGIN = 'https://web.example.test';
const FAKE_TOKEN = '1|fake-sanctum-token-for-tests';

const config: BffConfig = {
  host: '127.0.0.1',
  apiOrigin: 'https://api.example.test',
  port: 0,
  allowedOrigins: [ORIGIN],
  insecureDevCookies: false,
  sessionIdleSeconds: 3600,
  sessionMaxSeconds: 7200,
  upstreamTimeoutMs: 5000,
  maxBodyBytes: 1024,
  trustedProxies: parseTrustedProxies(''),
  redisUrl: null,
  reverb: null,
};

interface Call {
  url: string;
  method: string;
  headers: Headers;
  body: string | null;
}

function ok(data: unknown, statusCode = 200) {
  return new Response(JSON.stringify({ data, status: true, error: null, statusCode }), {
    status: 200,
    headers: { 'content-type': 'application/json', 'set-cookie': 'laravel_session=leak; Path=/' },
  });
}

function setup(responder: (call: Call) => Response | Promise<Response>) {
  const calls: Call[] = [];
  const store = new MemorySessionStore();
  const fakeFetch = (async (input: string | URL | Request, init?: RequestInit) => {
    const call: Call = {
      url: String(input),
      method: init?.method ?? 'GET',
      headers: new Headers(init?.headers),
      body: init?.body
        ? typeof init.body === 'string'
          ? init.body
          : new TextDecoder().decode(init.body as ArrayBuffer)
        : null,
    };
    calls.push(call);
    return responder(call);
  }) as typeof fetch;
  const app = createBffApp({ config, store, fetch: fakeFetch });
  return { app, calls, store };
}

/** Minimal cookie jar for app.request(). */
class Browser {
  cookies = new Map<string, string>();
  constructor(private readonly app: ReturnType<typeof createBffApp>) {}
  async request(path: string, init: RequestInit & { csrf?: boolean; origin?: string | null } = {}) {
    const headers = new Headers(init.headers);
    if (this.cookies.size) headers.set('cookie', [...this.cookies].map(([k, v]) => `${k}=${v}`).join('; '));
    if (init.origin !== null) headers.set('origin', init.origin ?? ORIGIN);
    if (init.csrf !== false && this.cookies.has('__Host-waffrli_csrf')) {
      headers.set('x-csrf-token', this.cookies.get('__Host-waffrli_csrf')!);
    }
    const res = await this.app.request(`http://bff.local${path}`, { ...init, headers });
    for (const line of res.headers.getSetCookie()) {
      const [pair] = line.split(';');
      const [name, ...rest] = (pair ?? '').split('=');
      const value = rest.join('=');
      if (!name) continue;
      if (/max-age=0/i.test(line) || value === '') this.cookies.delete(name.trim());
      else this.cookies.set(name.trim(), value);
    }
    return res;
  }
  json(path: string, body: unknown, init: RequestInit & { csrf?: boolean; origin?: string | null } = {}) {
    return this.request(path, {
      method: 'POST',
      body: JSON.stringify(body),
      headers: { 'content-type': 'application/json' },
      ...init,
    });
  }
}

async function signIn(browser: Browser) {
  await browser.request('/bff/session');
  return browser.json('/bff/auth/otp/verify', { phone: '+963912345678', code: '123456' });
}

const loggedInResponder = (call: Call) => {
  if (call.url.endsWith('/auth/otp/verify')) {
    return ok({ status: 'logged_in', token: FAKE_TOKEN, user: { id: 7, first_name: 'Test' } });
  }
  return ok({ user: { id: 7 } });
};

describe('BFF session and cookies', () => {
  it('issues a CSRF cookie and reports an anonymous session', async () => {
    const { app } = setup(loggedInResponder);
    const browser = new Browser(app);
    const res = await browser.request('/bff/session');
    const body = (await res.json()) as { data: { authenticated: boolean; csrfToken: string } };
    expect(body.data.authenticated).toBe(false);
    expect(browser.cookies.get('__Host-waffrli_csrf')).toBe(body.data.csrfToken);
    expect(res.headers.get('cache-control')).toBe('no-store');
  });

  it('keeps the Sanctum token server-side and sets a hardened session cookie', async () => {
    const { app, store } = setup(loggedInResponder);
    const browser = new Browser(app);
    const res = await signIn(browser);
    const text = await res.text();
    expect(res.status).toBe(200);
    expect(text).not.toContain(FAKE_TOKEN);
    expect(JSON.parse(text).data).toEqual({ status: 'logged_in', user: { id: 7, first_name: 'Test' } });

    const cookieLine = res.headers.getSetCookie().find((l) => l.startsWith('__Host-waffrli_session='))!;
    expect(cookieLine).toMatch(/HttpOnly/i);
    expect(cookieLine).toMatch(/Secure/i);
    expect(cookieLine).toMatch(/SameSite=Lax/i);
    expect(cookieLine).toMatch(/Path=\//);
    expect(cookieLine).not.toMatch(/Domain=/i);
    expect(cookieLine).not.toContain(FAKE_TOKEN);
    expect(store.size).toBe(1);

    const session = await browser.request('/bff/session');
    expect(((await session.json()) as { data: { authenticated: boolean } }).data.authenticated).toBe(true);
  });

  it('sends a stable web device id to Laravel, never the client value', async () => {
    const { app, calls } = setup(loggedInResponder);
    const browser = new Browser(app);
    await browser.request('/bff/session');
    await browser.json('/bff/auth/otp/verify', { phone: '+963912345678', code: '123456', device_id: 'attacker' });
    const sent = JSON.parse(calls[0]!.body!);
    expect(sent.device_id).toMatch(/^web-[0-9a-f]{32}$/);
    expect(sent.phone).toBe('+963912345678');
  });

  it('rotates the session id on login (no fixation)', async () => {
    const { app } = setup(loggedInResponder);
    const browser = new Browser(app);
    await browser.request('/bff/session');
    browser.cookies.set('__Host-waffrli_session', 'attacker-chosen-id');
    await browser.json('/bff/auth/otp/verify', { phone: '+963912345678', code: '123456' });
    expect(browser.cookies.get('__Host-waffrli_session')).not.toBe('attacker-chosen-id');
  });

  it('keeps the registration token server-side and injects it on register', async () => {
    const { app, calls } = setup((call) => {
      if (call.url.endsWith('/auth/otp/verify')) {
        return ok({ status: 'registration_required', registration_token: 'reg-secret', expires_in: 900 });
      }
      return ok({ token: FAKE_TOKEN, user: { id: 9 } });
    });
    const browser = new Browser(app);
    await browser.request('/bff/session');
    const verify = await browser.json('/bff/auth/otp/verify', { phone: '+963912345678', code: '123456' });
    const verifyText = await verify.text();
    expect(verifyText).not.toContain('reg-secret');
    expect(JSON.parse(verifyText).data).toEqual({ status: 'registration_required', expires_in: 900 });

    const reg = await browser.json('/bff/auth/register', {
      first_name: 'A',
      last_name: 'B',
      language: 'ar',
      registration_token: 'forged',
    });
    const regText = await reg.text();
    expect(regText).not.toContain(FAKE_TOKEN);
    expect(JSON.parse(calls[1]!.body!).registration_token).toBe('reg-secret');
  });

  it('refuses register without a pending registration', async () => {
    const { app, calls } = setup(loggedInResponder);
    const browser = new Browser(app);
    await browser.request('/bff/session');
    const res = await browser.json('/bff/auth/register', { first_name: 'A', last_name: 'B' });
    expect(res.status).toBe(422);
    expect(calls).toHaveLength(0);
  });

  it('passes verification failures through unchanged', async () => {
    const { app } = setup(
      () =>
        new Response(JSON.stringify({ data: null, status: false, error: 'رمز غير صحيح', statusCode: 422 }), {
          status: 422,
          headers: { 'content-type': 'application/json' },
        }),
    );
    const browser = new Browser(app);
    await browser.request('/bff/session');
    const res = await browser.json('/bff/auth/otp/verify', { phone: '+963912345678', code: '000000' });
    expect(res.status).toBe(422);
    expect(((await res.json()) as { error: string }).error).toBe('رمز غير صحيح');
    expect(browser.cookies.has('__Host-waffrli_session')).toBe(false);
  });

  it('logs out locally and upstream', async () => {
    const { app, calls, store } = setup(loggedInResponder);
    const browser = new Browser(app);
    await signIn(browser);
    const res = await browser.request('/bff/auth/logout', { method: 'POST' });
    expect(res.status).toBe(200);
    expect(calls.at(-1)!.url).toBe('https://api.example.test/api/v1/customer/auth/logout');
    expect(calls.at(-1)!.headers.get('authorization')).toBe(`Bearer ${FAKE_TOKEN}`);
    expect(store.size).toBe(0);
    expect(browser.cookies.has('__Host-waffrli_session')).toBe(false);
  });
});

describe('BFF CSRF protection', () => {
  it('rejects unsafe requests without the CSRF header', async () => {
    const { app, calls } = setup(loggedInResponder);
    const browser = new Browser(app);
    await browser.request('/bff/session');
    const res = await browser.json('/bff/auth/otp/verify', { phone: '+963912345678', code: '1' }, { csrf: false });
    expect(res.status).toBe(403);
    expect(calls).toHaveLength(0);
  });

  it('rejects a mismatched CSRF token', async () => {
    const { app } = setup(loggedInResponder);
    const browser = new Browser(app);
    await browser.request('/bff/session');
    const res = await browser.json(
      '/api/v1/customer/cart/items',
      {},
      { headers: { 'content-type': 'application/json', 'x-csrf-token': 'x'.repeat(43) }, csrf: false },
    );
    expect(res.status).toBe(403);
  });

  it('rejects a foreign or missing Origin even with a valid token', async () => {
    const { app } = setup(loggedInResponder);
    const browser = new Browser(app);
    await browser.request('/bff/session');
    expect((await browser.json('/bff/auth/logout', {}, { origin: 'https://evil.example' })).status).toBe(403);
    expect((await browser.json('/bff/auth/logout', {}, { origin: null })).status).toBe(403);
  });

  it('allows safe methods without a CSRF token', async () => {
    const { app } = setup(() => ok({ faqs: [] }));
    const res = await app.request('http://bff.local/api/v1/customer/content/faqs');
    expect(res.status).toBe(200);
  });
});

describe('BFF customer API proxy', () => {
  it('attaches the bearer token server-side and forwards only allowed headers', async () => {
    const { app, calls } = setup(loggedInResponder);
    const browser = new Browser(app);
    await signIn(browser);
    const res = await browser.request('/api/v1/customer/me?x=1', {
      headers: { 'accept-language': 'en', authorization: 'Bearer from-browser', 'x-forwarded-host': 'evil' },
    });
    expect(res.status).toBe(200);
    const call = calls.at(-1)!;
    expect(call.url).toBe('https://api.example.test/api/v1/customer/me?x=1');
    expect(call.headers.get('authorization')).toBe(`Bearer ${FAKE_TOKEN}`);
    expect(call.headers.get('accept-language')).toBe('en');
    expect(call.headers.get('cookie')).toBeNull();
    expect(call.headers.get('x-forwarded-host')).toBeNull();
    expect(res.headers.getSetCookie().some((l) => l.startsWith('laravel_session'))).toBe(false);
  });

  it('never forwards a browser-supplied Authorization header for anonymous users', async () => {
    const { app, calls } = setup(() => ok({ faqs: [] }));
    await app.request('http://bff.local/api/v1/customer/content/faqs', {
      headers: { authorization: 'Bearer stolen' },
    });
    expect(calls[0]!.headers.get('authorization')).toBeNull();
  });

  it('forwards the Idempotency-Key header and body on checkout', async () => {
    const { app, calls } = setup(loggedInResponder);
    const browser = new Browser(app);
    await signIn(browser);
    await browser.request('/api/v1/customer/carts/5/checkout', {
      method: 'POST',
      headers: { 'content-type': 'application/json', 'idempotency-key': '6f1c5a1e-2c55-4c3e-9d1e-7c3f5b1a9e10' },
      body: JSON.stringify({ address_id: 1 }),
    });
    const call = calls.at(-1)!;
    expect(call.headers.get('idempotency-key')).toBe('6f1c5a1e-2c55-4c3e-9d1e-7c3f5b1a9e10');
    expect(call.body).toBe('{"address_id":1}');
  });

  it.each([
    'auth/otp/verify',
    'auth/register',
    'auth/recovery/verify',
    'auth/logout',
    'device-tokens',
    'device-tokens/3',
  ])('blocks token-returning or mobile-only path %s on the raw proxy', async (path) => {
    const { app, calls } = setup(loggedInResponder);
    const browser = new Browser(app);
    await browser.request('/bff/session');
    const res = await browser.json(`/api/v1/customer/${path}`, {});
    expect(res.status).toBe(404);
    expect(calls).toHaveLength(0);
  });

  it('does not expose any Laravel area outside the customer API', async () => {
    const { app, calls } = setup(loggedInResponder);
    for (const path of [
      '/api/v1/admin/orders',
      '/api/v1/driver/me',
      `/api/v1/${'dev'}/otp`,
      '/api/v1/customer/../admin/x',
    ]) {
      const res = await app.request(`http://bff.local${path}`);
      expect([400, 404]).toContain(res.status);
    }
    expect(calls).toHaveLength(0);
  });

  it('ends the browser session on upstream 401 (token revoked or replaced)', async () => {
    let revoked = false;
    const { app, store } = setup((call) => {
      if (call.url.endsWith('/auth/otp/verify')) return loggedInResponder(call);
      if (revoked) {
        return new Response(JSON.stringify({ data: null, status: false, error: 'Unauthenticated', statusCode: 401 }), {
          status: 401,
          headers: { 'content-type': 'application/json' },
        });
      }
      return ok({});
    });
    const browser = new Browser(app);
    await signIn(browser);
    revoked = true;
    const res = await browser.request('/api/v1/customer/me');
    expect(res.status).toBe(401);
    expect(store.size).toBe(0);
    expect(browser.cookies.has('__Host-waffrli_session')).toBe(false);
  });

  it('treats HTTP 200 with statusCode 401 as a 401', async () => {
    let revoked = false;
    const { app, store } = setup((call) => {
      if (call.url.endsWith('/auth/otp/verify')) return loggedInResponder(call);
      return revoked
        ? new Response(JSON.stringify({ data: null, status: false, error: 'x', statusCode: 401 }), {
            status: 200,
            headers: { 'content-type': 'application/json' },
          })
        : ok({});
    });
    const browser = new Browser(app);
    await signIn(browser);
    revoked = true;
    await browser.request('/api/v1/customer/me');
    expect(store.size).toBe(0);
  });

  it('refuses oversized bodies before calling Laravel', async () => {
    const { app, calls } = setup(loggedInResponder);
    const browser = new Browser(app);
    await browser.request('/bff/session');
    const res = await browser.request('/api/v1/customer/me', {
      method: 'PATCH',
      body: 'x'.repeat(2048),
      headers: { 'content-type': 'application/json' },
    });
    expect(res.status).toBe(413);
    expect(calls).toHaveLength(0);
  });

  it('expires sessions after the absolute lifetime', async () => {
    let t = 1_000_000;
    const store = new MemorySessionStore(() => t);
    const app = createBffApp({
      config,
      store,
      now: () => t,
      fetch: (async (i: string | URL | Request) =>
        loggedInResponder({
          url: String(i),
          method: 'POST',
          headers: new Headers(),
          body: null,
        })) as typeof fetch,
    });
    const browser = new Browser(app);
    await signIn(browser);
    t += (config.sessionMaxSeconds + 1) * 1000;
    const res = await browser.request('/bff/session');
    expect(((await res.json()) as { data: { authenticated: boolean } }).data.authenticated).toBe(false);
  });
});

describe('BFF visitor IP forwarding', () => {
  function setupWithPeer(peer: string | undefined, trusted = '') {
    const calls: Call[] = [];
    const app = createBffApp({
      config: { ...config, trustedProxies: parseTrustedProxies(trusted) },
      store: new MemorySessionStore(),
      fetch: (async (input: string | URL | Request, init?: RequestInit) => {
        calls.push({
          url: String(input),
          method: init?.method ?? 'GET',
          headers: new Headers(init?.headers),
          body: null,
        });
        return ok({ faqs: [] });
      }) as typeof fetch,
      peerAddress: () => peer,
    });
    const get = (headers: Record<string, string> = {}) =>
      app.request('http://bff.local/api/v1/customer/content/faqs', { headers });
    return { app, calls, get };
  }

  it('sends the TCP peer as the visitor when no proxy is trusted, ignoring a spoofed header', async () => {
    const { calls, get } = setupWithPeer('198.51.100.20');
    await get({ 'x-forwarded-for': '203.0.113.7', forwarded: 'for=203.0.113.8', 'x-real-ip': '203.0.113.9' });
    expect(calls[0]!.headers.get('x-forwarded-for')).toBe('198.51.100.20');
    expect(calls[0]!.headers.get('forwarded')).toBeNull();
    expect(calls[0]!.headers.get('x-real-ip')).toBeNull();
  });

  it('takes the rightmost untrusted hop from a trusted reverse proxy, as one value', async () => {
    const { calls, get } = setupWithPeer('::ffff:127.0.0.1', '127.0.0.1');
    // The visitor wrote 203.0.113.7 themselves; the proxy appended the real address.
    await get({ 'x-forwarded-for': '203.0.113.7, 198.51.100.20' });
    expect(calls[0]!.headers.get('x-forwarded-for')).toBe('198.51.100.20');
  });

  it('does not let a direct (untrusted) caller pick its IP even if it claims a trusted one', async () => {
    const { calls, get } = setupWithPeer('198.51.100.20', '127.0.0.1');
    await get({ 'x-forwarded-for': '127.0.0.1' });
    expect(calls[0]!.headers.get('x-forwarded-for')).toBe('198.51.100.20');
  });

  it('forwards the visitor IP on the BFF auth endpoints too (OTP verify)', async () => {
    const { app, calls } = setupWithPeer('127.0.0.1', '127.0.0.1');
    const browser = new Browser(app);
    await browser.request('/bff/session');
    await browser.json(
      '/bff/auth/otp/verify',
      { phone: '+963912345678', code: '000000' },
      {
        headers: { 'content-type': 'application/json', 'x-forwarded-for': '198.51.100.30' },
      },
    );
    expect(calls.at(-1)!.url).toMatch(/auth\/otp\/verify$/);
    expect(calls.at(-1)!.headers.get('x-forwarded-for')).toBe('198.51.100.30');
  });

  it('sends no forwarding header when the peer is unknown', async () => {
    const { calls, get } = setupWithPeer(undefined, '127.0.0.1');
    await get({ 'x-forwarded-for': '203.0.113.7' });
    expect(calls[0]!.headers.get('x-forwarded-for')).toBeNull();
  });
});

describe('BFF pass-through of avatar uploads and realtime auth', () => {
  it('forwards a multipart avatar upload byte-for-byte with its boundary and the bearer token', async () => {
    const { app, calls } = setup((call) =>
      call.url.endsWith('/me/avatar')
        ? ok({ user: { id: 7, avatar_url: 'https://cdn/x.png' } })
        : loggedInResponder(call),
    );
    const browser = new Browser(app);
    await signIn(browser);
    const form = new FormData();
    form.set('avatar', new Blob([new Uint8Array([137, 80, 78, 71])], { type: 'image/png' }), 'a.png');
    const encoded = new Request('http://x', { method: 'POST', body: form });
    const contentType = encoded.headers.get('content-type')!;
    const body = await encoded.arrayBuffer();
    const res = await browser.request('/api/v1/customer/me/avatar', {
      method: 'POST',
      body,
      headers: { 'content-type': contentType },
    });
    expect(res.status).toBe(200);
    const call = calls.find((c) => c.url.endsWith('/me/avatar'))!;
    expect(call.headers.get('content-type')).toBe(contentType);
    expect(call.headers.get('authorization')).toBe(`Bearer ${FAKE_TOKEN}`);
    expect(call.body).toBe(new TextDecoder().decode(body));
  });

  it('forwards broadcasting/auth as a form and returns the raw {auth} body unchanged', async () => {
    const { app, calls } = setup((call) =>
      call.url.endsWith('/broadcasting/auth')
        ? new Response(JSON.stringify({ auth: 'app-key:signature' }), {
            status: 200,
            headers: { 'content-type': 'application/json' },
          })
        : loggedInResponder(call),
    );
    const browser = new Browser(app);
    await signIn(browser);
    const res = await browser.request('/api/v1/customer/broadcasting/auth', {
      method: 'POST',
      body: 'socket_id=123.456&channel_name=private-order.32',
      headers: { 'content-type': 'application/x-www-form-urlencoded' },
    });
    expect(res.status).toBe(200);
    expect(await res.json()).toEqual({ auth: 'app-key:signature' });
    const call = calls.find((c) => c.url.endsWith('/broadcasting/auth'))!;
    expect(call.body).toBe('socket_id=123.456&channel_name=private-order.32');
    expect(call.headers.get('content-type')).toBe('application/x-www-form-urlencoded');
    expect(call.headers.get('authorization')).toBe(`Bearer ${FAKE_TOKEN}`);
  });

  it('refuses realtime auth without CSRF (a cross-site page cannot subscribe as the customer)', async () => {
    const { app, calls } = setup(loggedInResponder);
    const browser = new Browser(app);
    await signIn(browser);
    const before = calls.length;
    const res = await browser.request('/api/v1/customer/broadcasting/auth', {
      method: 'POST',
      body: 'socket_id=1.2&channel_name=private-order.32',
      headers: { 'content-type': 'application/x-www-form-urlencoded' },
      csrf: false,
    });
    expect(res.status).toBe(403);
    expect(calls.length).toBe(before);
  });
});

describe('BFF config (fails closed)', () => {
  it('refuses insecure production settings', () => {
    const base = {
      NODE_ENV: 'production',
      BFF_API_ORIGIN: 'https://api.example.test',
      BFF_ALLOWED_ORIGINS: 'https://web.example.test',
      BFF_TRUSTED_PROXIES: '127.0.0.1,::1',
      BFF_REDIS_URL: 'redis://127.0.0.1:6379/0',
    };
    expect(() => loadConfig(base)).not.toThrow();
    expect(() => loadConfig({ ...base, BFF_REDIS_URL: '' })).toThrow(/BFF_REDIS_URL is required/);
    expect(() => loadConfig({ ...base, BFF_REDIS_URL: 'http://cache' })).toThrow(/redis:\/\//);
    expect(() => loadConfig({ ...base, BFF_INSECURE_DEV_COOKIES: 'true' })).toThrow();
    expect(() => loadConfig({ ...base, BFF_API_ORIGIN: 'http://api.example.test' })).toThrow();
    expect(() => loadConfig({ ...base, BFF_ALLOWED_ORIGINS: '' })).toThrow();
    expect(() => loadConfig({ ...base, BFF_ALLOWED_ORIGINS: 'http://web.example.test' })).toThrow();
    expect(() => loadConfig({ ...base, BFF_API_ORIGIN: 'https://api.example.test/api' })).toThrow();
  });

  it('allows plain HTTP to Laravel only over loopback or an explicit Docker service name', () => {
    const base = {
      NODE_ENV: 'production',
      BFF_ALLOWED_ORIGINS: 'https://web.example.test',
      BFF_TRUSTED_PROXIES: '172.31.10.10',
      BFF_REDIS_URL: 'redis://:secret@redis:6379/2',
    };
    expect(() => loadConfig({ ...base, BFF_API_ORIGIN: 'http://127.0.0.1:8000' })).not.toThrow();
    // A service name without the explicit opt-in is still refused.
    expect(() => loadConfig({ ...base, BFF_API_ORIGIN: 'http://backend-web:8080' })).toThrow(/https/);
    const docker = loadConfig({ ...base, BFF_API_ORIGIN: 'http://backend-web:8080', BFF_API_INTERNAL_HTTP: 'true' });
    expect(docker.apiOrigin).toBe('http://backend-web:8080');
    // The opt-in never covers a dotted (public) host name.
    expect(() =>
      loadConfig({ ...base, BFF_API_ORIGIN: 'http://api.example.test', BFF_API_INTERNAL_HTTP: 'true' }),
    ).toThrow(/single-label/);
  });

  it('listens on loopback unless BFF_HOST names an allowed address', () => {
    expect(loadConfig({}).host).toBe('127.0.0.1');
    expect(loadConfig({ BFF_HOST: '0.0.0.0' }).host).toBe('0.0.0.0');
    expect(() => loadConfig({ BFF_HOST: '203.0.113.5' })).toThrow(/BFF_HOST/);
  });

  it('requires internal trusted proxies in production', () => {
    const base = {
      NODE_ENV: 'production',
      BFF_API_ORIGIN: 'https://api.example.test',
      BFF_ALLOWED_ORIGINS: 'https://web.example.test',
      BFF_REDIS_URL: 'redis://127.0.0.1:6379/0',
    };
    expect(() => loadConfig(base)).toThrow(/BFF_TRUSTED_PROXIES is required/);
    expect(() => loadConfig({ ...base, BFF_TRUSTED_PROXIES: '' })).toThrow(/BFF_TRUSTED_PROXIES is required/);
    expect(() => loadConfig({ ...base, BFF_TRUSTED_PROXIES: '*' })).toThrow();
    expect(() => loadConfig({ ...base, BFF_TRUSTED_PROXIES: '0.0.0.0/0' })).toThrow();
    expect(() => loadConfig({ ...base, BFF_TRUSTED_PROXIES: '203.0.113.10' })).toThrow(/loopback or private/);
    expect(() => loadConfig({ ...base, BFF_TRUSTED_PROXIES: '10.0.0.0/4' })).toThrow(/loopback or private/);
    expect(() => loadConfig({ ...base, BFF_TRUSTED_PROXIES: '127.0.0.1,10.0.0.0/8,fd00::/8' })).not.toThrow();
    // Outside production nothing is trusted unless configured.
    expect(loadConfig({}).trustedProxies.entries).toEqual([]);
  });

  it('exposes only public Reverb settings, validated', async () => {
    expect(loadConfig({}).reverb).toBeNull();
    const reverb = loadConfig({
      REVERB_PUBLIC_APP_KEY: 'app-key',
      REVERB_PUBLIC_HOST: 'ws.example.test',
      REVERB_PUBLIC_PORT: '8443',
    }).reverb;
    expect(reverb).toEqual({ key: 'app-key', host: 'ws.example.test', port: 8443, scheme: 'https' });
    expect(() => loadConfig({ REVERB_PUBLIC_APP_KEY: 'k', REVERB_PUBLIC_HOST: 'https://x/y' })).toThrow();
    const app = createBffApp({
      config: { ...config, reverb },
      store: new MemorySessionStore(),
      fetch: (async () => ok({})) as typeof fetch,
    });
    const res = await app.request('http://bff.local/bff/config');
    expect(await res.json()).toEqual({ data: { reverb }, status: true, error: null, statusCode: 200 });
  });

  it('uses unprefixed, non-Secure cookies only in explicit dev mode', async () => {
    const app = createBffApp({
      config: { ...config, insecureDevCookies: true },
      store: new MemorySessionStore(),
      fetch: (async () => ok({})) as typeof fetch,
    });
    const res = await app.request('http://bff.local/bff/session');
    const line = res.headers.getSetCookie()[0]!;
    expect(line.startsWith('waffrli_csrf=')).toBe(true);
    expect(line).not.toMatch(/Secure/);
  });
});
