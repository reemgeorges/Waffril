import { Hono, type Context } from 'hono';
import { getCookie, setCookie, deleteCookie } from 'hono/cookie';
import { getConnInfo } from '@hono/node-server/conninfo';
import { randomBytes, timingSafeEqual } from 'node:crypto';
import { resolveClientIp } from './client-ip';
import type { BffConfig } from './config';
import { newDeviceId, newSessionId, type SessionRecord, type SessionStore } from './session-store';

/**
 * WAFFRLI customer-web BFF (auth option B).
 *
 * - The browser talks only to this same-origin server (`/bff/*`, `/api/v1/customer/*`).
 * - The Laravel Sanctum token is kept server-side in the session store and
 *   attached as `Authorization: Bearer` when proxying. It is never sent to the
 *   browser: token-returning endpoints go through `/bff/auth/*`, which strips it.
 * - Session cookie: HttpOnly, Secure, SameSite=Lax, `__Host-` prefix.
 * - CSRF: every unsafe request needs an allowed `Origin` AND a matching
 *   double-submit token (`X-CSRF-Token` header == CSRF cookie).
 * - No business logic: bodies and responses pass through unchanged.
 * - Visitor IP: Laravel receives exactly one `X-Forwarded-For`, computed here
 *   from the TCP peer and trusted proxies only (client-ip.ts). Client-supplied
 *   forwarding headers are never passed through.
 */

export interface BffDeps {
  config: BffConfig;
  store: SessionStore;
  /** Upstream fetch (injected for tests). */
  fetch?: typeof fetch;
  now?: () => number;
  /** TCP peer address of the incoming request (injected for tests; defaults to the Node socket). */
  peerAddress?: (c: Context) => string | undefined;
}

function socketPeerAddress(c: Context): string | undefined {
  try {
    return getConnInfo(c).remote.address;
  } catch {
    return undefined; // not running on a Node socket (e.g. app.request() in tests)
  }
}

const SAFE_METHODS = new Set(['GET', 'HEAD', 'OPTIONS']);
const CUSTOMER_PREFIX = '/api/v1/customer/';

/** Endpoints that return a bearer token or consume BFF-held state: only via /bff/auth/*. */
const BFF_ONLY_PATHS = new Set(['auth/otp/verify', 'auth/register', 'auth/recovery/verify', 'auth/logout']);

/** Mobile-only endpoints the website must not call. */
const BLOCKED_PATHS = [/^device-tokens(\/|$)/];

/** Request headers forwarded upstream (everything else is dropped, incl. Cookie). */
const FORWARD_REQUEST_HEADERS = ['accept', 'accept-language', 'content-type', 'idempotency-key'];

/** Response headers passed back (Set-Cookie from Laravel is never forwarded). */
const FORWARD_RESPONSE_HEADERS = ['content-type', 'retry-after', 'x-ratelimit-limit', 'x-ratelimit-remaining'];

interface Envelope {
  data?: unknown;
  status?: unknown;
  error?: unknown;
  statusCode?: unknown;
}

function isSuccess(status: unknown): boolean {
  return status === true || status === 1 || status === '1';
}

/** The real status: when HTTP is 200 the body's statusCode wins (handoff 04 §1.2). */
export function effectiveStatus(httpStatus: number, body: Envelope | null): number {
  if (httpStatus === 200 && body && typeof body.statusCode === 'number' && !isSuccess(body.status)) {
    return body.statusCode;
  }
  return httpStatus;
}

function safeEqual(a: string, b: string): boolean {
  const ab = Buffer.from(a);
  const bb = Buffer.from(b);
  return ab.length === bb.length && timingSafeEqual(ab, bb);
}

function envelope(status: number, error: string, data: unknown = null) {
  return { data, status: false, error, statusCode: status };
}

export function createBffApp({
  config,
  store,
  fetch: upstreamFetch = fetch,
  now = Date.now,
  peerAddress = socketPeerAddress,
}: BffDeps) {
  const secure = !config.insecureDevCookies;
  const SESSION_COOKIE = secure ? '__Host-waffrli_session' : 'waffrli_session';
  const CSRF_COOKIE = secure ? '__Host-waffrli_csrf' : 'waffrli_csrf';
  const cookieBase = { path: '/', secure, sameSite: 'Lax' as const };

  const app = new Hono();

  // ---- helpers -------------------------------------------------------------

  async function loadSession(c: Context): Promise<{ id: string; record: SessionRecord } | null> {
    const id = getCookie(c, SESSION_COOKIE);
    if (!id) return null;
    const record = await store.get(id);
    if (!record) return null;
    const t = now();
    if (t - record.createdAt > config.sessionMaxSeconds * 1000) {
      await store.delete(id);
      return null;
    }
    return { id, record };
  }

  async function saveSession(c: Context, id: string, record: SessionRecord): Promise<void> {
    record.lastSeenAt = now();
    const remainingMax = Math.max(1, Math.floor((record.createdAt + config.sessionMaxSeconds * 1000 - now()) / 1000));
    const ttl = Math.min(config.sessionIdleSeconds, remainingMax);
    await store.set(id, record, ttl);
    setCookie(c, SESSION_COOKIE, id, { ...cookieBase, httpOnly: true, maxAge: ttl });
  }

  /** Destroys the server record and clears the cookie (logout, 401, expiry). */
  async function destroySession(c: Context, id: string | null): Promise<void> {
    if (id) await store.delete(id);
    deleteCookie(c, SESSION_COOKIE, { ...cookieBase, httpOnly: true });
  }

  /** New session id on every privilege change (prevents session fixation). */
  async function rotateSession(
    c: Context,
    previous: { id: string; record: SessionRecord } | null,
    patch: Partial<SessionRecord>,
  ) {
    if (previous) await store.delete(previous.id);
    const t = now();
    const record: SessionRecord = {
      deviceId: previous?.record.deviceId ?? newDeviceId(),
      createdAt: t,
      lastSeenAt: t,
      ...patch,
    };
    await saveSession(c, newSessionId(), record);
  }

  function ensureCsrfCookie(c: Context): string {
    let token = getCookie(c, CSRF_COOKIE);
    if (!token || !/^[A-Za-z0-9_-]{43}$/.test(token)) {
      token = randomBytes(32).toString('base64url');
    }
    // Readable by the SPA (double-submit); SameSite=Lax; refreshed on each session read.
    setCookie(c, CSRF_COOKIE, token, { ...cookieBase, httpOnly: false, maxAge: config.sessionMaxSeconds });
    return token;
  }

  async function callUpstream(
    c: Context,
    path: string,
    init: { method: string; body?: string | ArrayBuffer | null; headers?: Record<string, string>; token?: string },
  ): Promise<Response> {
    const headers = new Headers();
    for (const name of FORWARD_REQUEST_HEADERS) {
      const value = c.req.header(name);
      if (value) headers.set(name, value);
    }
    headers.set('accept', 'application/json');
    // Set (never appended to) by the BFF. If the peer is unknown, send none:
    // Laravel then counts the BFF's own address, which can only share a bucket.
    const clientIp = resolveClientIp(peerAddress(c), c.req.header('x-forwarded-for'), config.trustedProxies);
    if (clientIp) headers.set('x-forwarded-for', clientIp);
    for (const [k, v] of Object.entries(init.headers ?? {})) headers.set(k, v);
    if (init.token) headers.set('authorization', `Bearer ${init.token}`);
    const url = `${config.apiOrigin}${CUSTOMER_PREFIX}${path}${new URL(c.req.url).search}`;
    return upstreamFetch(url, {
      method: init.method,
      headers,
      body: init.body ?? null,
      redirect: 'manual',
      signal: AbortSignal.timeout(config.upstreamTimeoutMs),
    });
  }

  async function readJson(res: Response): Promise<Envelope | null> {
    const text = await res.text();
    if (!text) return null;
    try {
      const parsed: unknown = JSON.parse(text);
      return parsed && typeof parsed === 'object' ? (parsed as Envelope) : null;
    } catch {
      return null;
    }
  }

  async function readBody(c: Context): Promise<ArrayBuffer | null> {
    const declared = Number(c.req.header('content-length') ?? '0');
    if (declared > config.maxBodyBytes) return Promise.reject(new PayloadTooLarge());
    const buf = await c.req.arrayBuffer();
    if (buf.byteLength > config.maxBodyBytes) return Promise.reject(new PayloadTooLarge());
    return buf.byteLength ? buf : null;
  }

  async function readJsonBody(c: Context): Promise<Record<string, unknown>> {
    try {
      const body: unknown = await c.req.json();
      return body && typeof body === 'object' && !Array.isArray(body) ? (body as Record<string, unknown>) : {};
    } catch {
      return {};
    }
  }

  // ---- global middleware -----------------------------------------------------

  app.use('*', async (c, next) => {
    await next();
    c.header('Cache-Control', 'no-store');
    c.header('X-Content-Type-Options', 'nosniff');
    c.header('Referrer-Policy', 'same-origin');
  });

  // CSRF: Origin allowlist + double-submit token on every unsafe method.
  app.use('*', async (c, next) => {
    if (SAFE_METHODS.has(c.req.method)) return next();
    const origin = c.req.header('origin');
    if (!origin || !config.allowedOrigins.includes(origin)) {
      return c.json(envelope(403, 'Origin not allowed'), 403);
    }
    const cookie = getCookie(c, CSRF_COOKIE);
    const header = c.req.header('x-csrf-token');
    if (!cookie || !header || !safeEqual(cookie, header)) {
      return c.json(envelope(403, 'CSRF token missing or invalid'), 403);
    }
    return next();
  });

  app.onError((err, c) => {
    if (err instanceof PayloadTooLarge) return c.json(envelope(413, 'Payload too large'), 413);
    if (err instanceof Error && (err.name === 'TimeoutError' || err.name === 'AbortError')) {
      return c.json(envelope(504, 'Upstream timeout'), 504);
    }
    // Never echo internals (could contain upstream details).
    console.error('[bff] unexpected error', err instanceof Error ? err.name : 'unknown');
    return c.json(envelope(502, 'Bad gateway'), 502);
  });

  // ---- BFF endpoints ---------------------------------------------------------

  app.get('/bff/health', (c) => c.json({ ok: true }));

  /** Public runtime settings for the SPA (Reverb app key/host/port only; never a secret). */
  app.get('/bff/config', (c) =>
    c.json({ data: { reverb: config.reverb }, status: true, error: null, statusCode: 200 }),
  );

  /** Session state for the SPA. Never includes the token. Also issues the CSRF cookie. */
  app.get('/bff/session', async (c) => {
    const csrfToken = ensureCsrfCookie(c);
    const session = await loadSession(c);
    const authenticated = Boolean(session?.record.token);
    const registrationPending = Boolean(
      session?.record.registrationToken && (session.record.registrationExpiresAt ?? 0) > now(),
    );
    if (session) await saveSession(c, session.id, session.record); // sliding idle timeout
    return c.json({
      data: { authenticated, registrationPending, csrfToken },
      status: true,
      error: null,
      statusCode: 200,
    });
  });

  /**
   * Shared handler for E02 (otp/verify) and E05 (recovery/verify).
   * logged_in -> token kept server-side; registration_required -> registration token kept server-side.
   */
  async function verify(c: Context, path: 'auth/otp/verify' | 'auth/recovery/verify') {
    const previous = await loadSession(c);
    const deviceId = previous?.record.deviceId ?? newDeviceId();
    const input = await readJsonBody(c);
    const body = JSON.stringify({
      phone: input.phone,
      code: input.code,
      device_id: deviceId,
      device_name: typeof input.device_name === 'string' ? input.device_name.slice(0, 100) : 'WAFFRLI Web',
    });
    const res = await callUpstream(c, path, {
      method: 'POST',
      body,
      headers: { 'content-type': 'application/json' },
    });
    const json = await readJson(res);
    const status = effectiveStatus(res.status, json);
    if (!json || !isSuccess(json.status) || status >= 300) {
      return c.json(json ?? envelope(status, 'Upstream error'), toHttp(res.status));
    }
    const data = (json.data ?? {}) as Record<string, unknown>;
    const token = typeof data.token === 'string' ? data.token : undefined;
    if (token) {
      await rotateSession(c, previous ? { ...previous, record: { ...previous.record, deviceId } } : null, {
        token,
        deviceId,
      });
      return c.json({ ...json, data: { status: 'logged_in', user: data.user ?? null } }, 200);
    }
    if (data.status === 'registration_required' && typeof data.registration_token === 'string') {
      const expiresIn = typeof data.expires_in === 'number' ? data.expires_in : 900;
      await rotateSession(c, previous ? { ...previous, record: { ...previous.record, deviceId } } : null, {
        deviceId,
        registrationToken: data.registration_token,
        registrationExpiresAt: now() + expiresIn * 1000,
      });
      return c.json({ ...json, data: { status: 'registration_required', expires_in: expiresIn } }, 200);
    }
    return c.json(envelope(502, 'Unexpected upstream response'), 502);
  }

  app.post('/bff/auth/otp/verify', (c) => verify(c, 'auth/otp/verify'));
  app.post('/bff/auth/recovery/verify', (c) => verify(c, 'auth/recovery/verify'));

  /** E03: the registration token never left the server; it is injected here. */
  app.post('/bff/auth/register', async (c) => {
    const session = await loadSession(c);
    const record = session?.record;
    if (!session || !record?.registrationToken || (record.registrationExpiresAt ?? 0) <= now()) {
      // Same meaning as Laravel's 422 "registration session expired": verify the phone again.
      return c.json(envelope(422, 'Registration session expired'), 422);
    }
    const input = await readJsonBody(c);
    const body = JSON.stringify({
      registration_token: record.registrationToken,
      first_name: input.first_name,
      last_name: input.last_name,
      language: input.language,
      device_id: record.deviceId,
      device_name: 'WAFFRLI Web',
    });
    const res = await callUpstream(c, 'auth/register', {
      method: 'POST',
      body,
      headers: { 'content-type': 'application/json' },
    });
    const json = await readJson(res);
    const status = effectiveStatus(res.status, json);
    if (!json || !isSuccess(json.status) || status >= 300) {
      if (status === 422 && !hasFieldErrors(json)) {
        // Token expired/used upstream: drop it so the SPA restarts phone verification.
        await rotateSession(c, session, { deviceId: record.deviceId });
      }
      return c.json(json ?? envelope(status, 'Upstream error'), toHttp(res.status));
    }
    const data = (json.data ?? {}) as Record<string, unknown>;
    if (typeof data.token !== 'string') return c.json(envelope(502, 'Unexpected upstream response'), 502);
    await rotateSession(c, session, { token: data.token, deviceId: record.deviceId });
    return c.json({ ...json, data: { status: 'logged_in', user: data.user ?? null } }, 200);
  });

  /** E06: always clears the local session, even if Laravel is unreachable. */
  app.post('/bff/auth/logout', async (c) => {
    const session = await loadSession(c);
    if (session?.record.token) {
      try {
        await callUpstream(c, 'auth/logout', {
          method: 'POST',
          token: session.record.token,
          body: JSON.stringify({ device_id: session.record.deviceId }),
          headers: { 'content-type': 'application/json' },
        });
      } catch {
        // Local logout must still succeed.
      }
    }
    await destroySession(c, session?.id ?? null);
    return c.json({ data: null, status: true, error: null, statusCode: 200 });
  });

  // ---- customer API proxy ----------------------------------------------------

  app.all('/api/v1/customer/*', async (c) => {
    const path = new URL(c.req.url).pathname.slice(CUSTOMER_PREFIX.length);
    if (!/^[A-Za-z0-9_\-/.]*$/.test(path) || path.split('/').some((s) => s === '..' || s === '.')) {
      return c.json(envelope(400, 'Invalid path'), 400);
    }
    if (BFF_ONLY_PATHS.has(path.replace(/\/$/, ''))) {
      return c.json(envelope(404, 'Not found'), 404);
    }
    if (BLOCKED_PATHS.some((re) => re.test(path))) {
      return c.json(envelope(404, 'Not found'), 404);
    }
    const session = await loadSession(c);
    const token = session?.record.token;
    const body = SAFE_METHODS.has(c.req.method) ? null : await readBody(c);
    const res = await callUpstream(c, path, { method: c.req.method, body, ...(token ? { token } : {}) });

    const contentType = res.headers.get('content-type') ?? '';
    const raw = await res.arrayBuffer();
    let status = res.status;
    if (contentType.includes('json') && raw.byteLength) {
      try {
        status = effectiveStatus(res.status, JSON.parse(new TextDecoder().decode(raw)) as Envelope);
      } catch {
        // non-JSON body: keep HTTP status
      }
    }
    if (status === 401 && session) {
      // Token revoked / replaced by another device: end the browser session.
      await destroySession(c, session.id);
    } else if (session) {
      await saveSession(c, session.id, session.record);
    }
    for (const name of FORWARD_RESPONSE_HEADERS) {
      const v = res.headers.get(name);
      if (v) c.header(name, v);
    }
    return raw.byteLength ? c.body(raw, toHttp(res.status)) : c.body(null, toHttp(res.status));
  });

  // Anything else under /api (other Laravel areas, the dev OTP routes, admin, driver…) is not exposed.
  app.all('/api/*', (c) => c.json(envelope(404, 'Not found'), 404));

  return app;
}

class PayloadTooLarge extends Error {
  override name = 'PayloadTooLarge';
}

function hasFieldErrors(json: Envelope | null): boolean {
  const errors = (json as { errors?: unknown } | null)?.errors;
  return Boolean(errors && typeof errors === 'object');
}

/** Upstream redirects are never followed or forwarded. */
function toHttp(status: number): 200 | 400 | 401 | 403 | 404 | 409 | 422 | 429 | 500 | 502 | 503 {
  const allowed = [200, 400, 401, 403, 404, 409, 422, 429, 500, 502, 503] as const;
  if ((allowed as readonly number[]).includes(status)) return status as (typeof allowed)[number];
  if (status >= 200 && status < 300) return 200;
  if (status >= 300 && status < 400) return 502;
  if (status >= 400 && status < 500) return 400;
  return status === 504 ? 502 : 500;
}
