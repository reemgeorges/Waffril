import { parseTrustedProxies, type TrustedProxies } from './client-ip';

/**
 * BFF configuration from the environment. Fails closed: a production start
 * with insecure cookies, a non-HTTPS upstream or no allowed origins refuses
 * to boot instead of running in a weakened mode.
 */
export interface BffConfig {
  /** Laravel origin, e.g. https://api.example.com (no trailing slash, no path). */
  readonly apiOrigin: string;
  /** Listen address (`BFF_HOST`): 127.0.0.1 by default; 0.0.0.0 inside a container on a private network. */
  readonly host: string;
  readonly port: number;
  /** Exact browser origins allowed to make state-changing requests. */
  readonly allowedOrigins: readonly string[];
  /** Dev only: drop `Secure` and the `__Host-` prefix so http://localhost works. */
  readonly insecureDevCookies: boolean;
  /** Idle timeout of a browser session (seconds). */
  readonly sessionIdleSeconds: number;
  /** Absolute lifetime of a browser session (seconds). */
  readonly sessionMaxSeconds: number;
  /** Upstream request timeout (ms). */
  readonly upstreamTimeoutMs: number;
  /** Maximum request body forwarded upstream (bytes). */
  readonly maxBodyBytes: number;
  /**
   * Reverse proxies whose `X-Forwarded-For` is believed (`BFF_TRUSTED_PROXIES`).
   * Empty = trust nobody: the TCP peer is the visitor. See client-ip.ts.
   */
  readonly trustedProxies: TrustedProxies;
  /** Redis URL for the production session store (`BFF_REDIS_URL`); required in production. */
  readonly redisUrl: string | null;
  /** Public Reverb settings handed to the browser by `GET /bff/config` (no secrets). */
  readonly reverb: ReverbPublicConfig | null;
}

export interface ReverbPublicConfig {
  readonly key: string;
  readonly host: string;
  readonly port: number;
  readonly scheme: 'https' | 'http';
}

const LOCAL_HOSTS = new Set(['localhost', '127.0.0.1', '::1', '[::1]']);
const LISTEN_HOSTS = new Set(['127.0.0.1', '::1', '0.0.0.0', '::']);
/** A single-label name such as `backend-web`: a container on a private Docker network, never a public host. */
const INTERNAL_SERVICE = /^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/;

function int(value: string | undefined, fallback: number, name: string): number {
  if (value === undefined || value === '') return fallback;
  if (!/^\d+$/.test(value)) throw new Error(`${name} must be a positive integer`);
  return Number.parseInt(value, 10);
}

function origin(value: string, name: string): string {
  let url: URL;
  try {
    url = new URL(value);
  } catch {
    throw new Error(`${name} is not a valid URL: ${value}`);
  }
  if (url.pathname !== '/' || url.search || url.hash || url.username || url.password) {
    throw new Error(`${name} must be a bare origin (scheme://host[:port]): ${value}`);
  }
  return url.origin;
}

export function loadConfig(env: Record<string, string | undefined> = process.env): BffConfig {
  const production = env.NODE_ENV === 'production';
  const apiOrigin = origin(env.BFF_API_ORIGIN ?? 'http://127.0.0.1:8000', 'BFF_API_ORIGIN');
  const allowedOrigins = (env.BFF_ALLOWED_ORIGINS ?? (production ? '' : 'http://localhost:5173'))
    .split(',')
    .map((o) => o.trim())
    .filter(Boolean)
    .map((o) => origin(o, 'BFF_ALLOWED_ORIGINS'));
  const insecureDevCookies = env.BFF_INSECURE_DEV_COOKIES === 'true';
  const trustedProxiesRaw = env.BFF_TRUSTED_PROXIES ?? '';
  const trustedProxies = parseTrustedProxies(trustedProxiesRaw, { requireInternal: production });

  const host = env.BFF_HOST?.trim() || '127.0.0.1';
  if (!LISTEN_HOSTS.has(host)) throw new Error('BFF_HOST must be 127.0.0.1, ::1, 0.0.0.0 or ::');
  // Plain HTTP to Laravel is allowed in production only over loopback, or to a
  // single-label Docker service name when BFF_API_INTERNAL_HTTP=true says so
  // explicitly (the private network carries the hop; TLS ends at the edge).
  const apiUrl = new URL(apiOrigin);
  const internalHttp = env.BFF_API_INTERNAL_HTTP === 'true' && INTERNAL_SERVICE.test(apiUrl.hostname);
  if (env.BFF_API_INTERNAL_HTTP === 'true' && !internalHttp) {
    throw new Error(
      'BFF_API_INTERNAL_HTTP needs a single-label service name in BFF_API_ORIGIN, e.g. http://backend-web:8080',
    );
  }

  if (production) {
    if (insecureDevCookies) throw new Error('BFF_INSECURE_DEV_COOKIES must not be set in production');
    if (apiUrl.protocol !== 'https:' && !LOCAL_HOSTS.has(apiUrl.hostname) && !internalHttp) {
      throw new Error('BFF_API_ORIGIN must use https in production');
    }
    if (allowedOrigins.length === 0) throw new Error('BFF_ALLOWED_ORIGINS is required in production');
    if (allowedOrigins.some((o) => !o.startsWith('https://'))) {
      throw new Error('BFF_ALLOWED_ORIGINS must all be https in production');
    }
    // The BFF is never exposed directly (loopback, or a private container
    // network), so in production a reverse proxy always sits in front of it. Without its address the BFF would report the proxy
    // as every visitor's IP; refuse to start rather than silently share limits.
    if (trustedProxies.entries.length === 0) {
      throw new Error('BFF_TRUSTED_PROXIES is required in production (the reverse proxy address, e.g. 127.0.0.1)');
    }
  }

  const redisUrl = env.BFF_REDIS_URL?.trim() || null;
  if (redisUrl && !/^rediss?:\/\//.test(redisUrl))
    throw new Error('BFF_REDIS_URL must start with redis:// or rediss://');
  if (production && !redisUrl) {
    throw new Error('BFF_REDIS_URL is required in production (the in-memory session store is dev-only)');
  }

  let reverb: ReverbPublicConfig | null = null;
  const reverbKey = env.REVERB_PUBLIC_APP_KEY?.trim();
  if (reverbKey) {
    if (!/^[A-Za-z0-9_-]{1,128}$/.test(reverbKey)) throw new Error('REVERB_PUBLIC_APP_KEY has unexpected characters');
    const host = env.REVERB_PUBLIC_HOST?.trim() ?? '';
    if (!/^[A-Za-z0-9.-]{1,253}$/.test(host)) throw new Error('REVERB_PUBLIC_HOST must be a host name');
    const scheme = env.REVERB_PUBLIC_SCHEME === 'http' ? 'http' : 'https';
    if (production && scheme !== 'https') throw new Error('REVERB_PUBLIC_SCHEME must be https in production');
    reverb = {
      key: reverbKey,
      host,
      port: int(env.REVERB_PUBLIC_PORT, scheme === 'https' ? 443 : 80, 'REVERB_PUBLIC_PORT'),
      scheme,
    };
  }

  return {
    apiOrigin,
    host,
    port: int(env.BFF_PORT, 8787, 'BFF_PORT'),
    allowedOrigins,
    insecureDevCookies,
    sessionIdleSeconds: int(env.BFF_SESSION_IDLE_SECONDS, 7 * 24 * 3600, 'BFF_SESSION_IDLE_SECONDS'),
    sessionMaxSeconds: int(env.BFF_SESSION_MAX_SECONDS, 30 * 24 * 3600, 'BFF_SESSION_MAX_SECONDS'),
    upstreamTimeoutMs: int(env.BFF_UPSTREAM_TIMEOUT_MS, 20_000, 'BFF_UPSTREAM_TIMEOUT_MS'),
    maxBodyBytes: int(env.BFF_MAX_BODY_BYTES, 6 * 1024 * 1024, 'BFF_MAX_BODY_BYTES'),
    trustedProxies,
    redisUrl,
    reverb,
  };
}
