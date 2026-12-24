import { parseEnvelope } from './envelope';
import { ApiError, kindForStatus } from './errors';

/**
 * Same-origin HTTP client. The browser never holds the Laravel token: the BFF
 * attaches it. This client adds `Accept-Language`, the CSRF header on unsafe
 * methods, and the `Idempotency-Key` when asked (checkout only).
 */
export interface HttpClientOptions {
  fetch?: typeof fetch;
  getLanguage: () => string;
  getCsrfToken: () => string | null;
  /** Called once per 401 so the app can clear its session state. */
  onUnauthorized?: () => void;
  timeoutMs?: number;
}

export interface RequestOptions {
  query?: Record<string, string | number | boolean | null | undefined>;
  body?: unknown;
  idempotencyKey?: string;
  signal?: AbortSignal;
}

const UNSAFE = new Set(['POST', 'PUT', 'PATCH', 'DELETE']);
export const CUSTOMER_API_BASE = '/api/v1/customer/';

/** Relative customer endpoint, e.g. "content/faqs" or "orders/12". */
function assertRelativePath(path: string): void {
  if (!/^[a-z0-9][a-z0-9_\-/]*$/i.test(path) || path.includes('..') || path.includes('//')) {
    throw new TypeError(`Invalid API path: ${path}`);
  }
}

export function buildUrl(base: string, path: string, query?: RequestOptions['query']): string {
  const params = new URLSearchParams();
  for (const [k, v] of Object.entries(query ?? {})) {
    if (v !== undefined && v !== null) params.set(k, String(v));
  }
  const qs = params.toString();
  return `${base}${path}${qs ? `?${qs}` : ''}`;
}

export function createHttpClient(options: HttpClientOptions) {
  const doFetch = options.fetch ?? ((...args: Parameters<typeof fetch>) => fetch(...args));
  const timeoutMs = options.timeoutMs ?? 25_000;

  async function send<T>(method: string, url: string, opts: RequestOptions = {}): Promise<T> {
    const headers: Record<string, string> = {
      Accept: 'application/json',
      'Accept-Language': options.getLanguage(),
    };
    let body: BodyInit | undefined;
    if (opts.body instanceof FormData) {
      body = opts.body;
    } else if (opts.body !== undefined) {
      headers['Content-Type'] = 'application/json';
      body = JSON.stringify(opts.body);
    }
    if (UNSAFE.has(method)) {
      const csrf = options.getCsrfToken();
      if (csrf) headers['X-CSRF-Token'] = csrf;
    }
    if (opts.idempotencyKey) headers['Idempotency-Key'] = opts.idempotencyKey;

    const timeout = AbortSignal.timeout(timeoutMs);
    const signal = opts.signal ? AbortSignal.any([opts.signal, timeout]) : timeout;

    let res: Response;
    try {
      res = await doFetch(url, { method, headers, body: body ?? null, credentials: 'same-origin', signal });
    } catch (error) {
      if (opts.signal?.aborted) throw error; // caller cancelled (e.g. query unmounted)
      throw new ApiError('network', null, null);
    }

    let json: unknown = null;
    const text = await res.text().catch(() => '');
    if (text) {
      try {
        json = JSON.parse(text);
      } catch {
        json = null;
      }
    }
    const parsed = parseEnvelope<T>(res.status, json);
    if (parsed.ok) return parsed.data;

    const kind = kindForStatus(parsed.status, parsed.fieldErrors !== null);
    if (kind === 'unauthorized') options.onUnauthorized?.();
    const retryAfterHeader = res.headers.get('retry-after');
    const retryAfter =
      retryAfterHeader && /^\d+$/.test(retryAfterHeader) ? Number.parseInt(retryAfterHeader, 10) : null;
    throw new ApiError(kind, parsed.status, parsed.message, parsed.fieldErrors, retryAfter, parsed.code);
  }

  return {
    /** Customer API (proxied by the BFF): `api.get('content/faqs')`. */
    get: <T>(path: string, opts?: RequestOptions) => {
      assertRelativePath(path);
      return send<T>('GET', buildUrl(CUSTOMER_API_BASE, path, opts?.query), opts);
    },
    post: <T>(path: string, body?: unknown, opts?: RequestOptions) => {
      assertRelativePath(path);
      return send<T>('POST', buildUrl(CUSTOMER_API_BASE, path, opts?.query), { ...opts, body });
    },
    put: <T>(path: string, body?: unknown, opts?: RequestOptions) => {
      assertRelativePath(path);
      return send<T>('PUT', buildUrl(CUSTOMER_API_BASE, path, opts?.query), { ...opts, body });
    },
    patch: <T>(path: string, body?: unknown, opts?: RequestOptions) => {
      assertRelativePath(path);
      return send<T>('PATCH', buildUrl(CUSTOMER_API_BASE, path, opts?.query), { ...opts, body });
    },
    delete: <T>(path: string, opts?: RequestOptions) => {
      assertRelativePath(path);
      return send<T>('DELETE', buildUrl(CUSTOMER_API_BASE, path, opts?.query), opts);
    },
    /** BFF's own endpoints (`/bff/...`). */
    bff: <T>(method: 'GET' | 'POST', path: string, body?: unknown) => {
      assertRelativePath(path);
      return send<T>(method, `/bff/${path}`, { body });
    },
  };
}

export type HttpClient = ReturnType<typeof createHttpClient>;
