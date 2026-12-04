import { BlockList, isIP } from 'node:net';

/**
 * Visitor IP resolution for the BFF.
 *
 * Laravel rate-limits OTP requests, OTP verification and public content per
 * client IP. The BFF is the only caller of Laravel, so without help Laravel
 * would see the BFF's own address for every visitor and all visitors would
 * share one bucket. The BFF therefore tells Laravel the visitor's IP in a
 * single `X-Forwarded-For` value that it computes itself.
 *
 * Trust rule: a forwarding header is believed only when the TCP peer that
 * sent it is an explicitly configured proxy (`BFF_TRUSTED_PROXIES`). In that
 * case the visitor is the RIGHTMOST address in `X-Forwarded-For` that is not
 * itself a trusted proxy. Every address to its left was written by someone
 * we do not trust and is ignored, so a visitor cannot choose their own IP.
 * When anything is missing or malformed, the result falls back to the TCP
 * peer: worst case, visitors share a bucket. They never escape one.
 */

export interface TrustedProxies {
  /** True when `address` (already normalised) is a configured proxy. */
  has(address: string): boolean;
  /** The entries as configured, for logs and diagnostics. */
  readonly entries: readonly string[];
}

/** Strips the IPv4-mapped IPv6 prefix (`::ffff:127.0.0.1` -> `127.0.0.1`) and IPv6 zone ids; null if not an IP. */
export function normalizeIp(value: string | undefined | null): string | null {
  if (!value) return null;
  let ip = value.trim();
  const mapped = /^::ffff:(\d{1,3}(?:\.\d{1,3}){3})$/i.exec(ip);
  if (mapped?.[1]) ip = mapped[1];
  const zone = ip.indexOf('%');
  if (zone !== -1 && isIP(ip) === 6) ip = ip.slice(0, zone);
  return isIP(ip) ? ip.toLowerCase() : null;
}

function family(ip: string): 'ipv4' | 'ipv6' {
  return isIP(ip) === 4 ? 'ipv4' : 'ipv6';
}

interface ParsedEntry {
  address: string;
  prefix: number;
  type: 'ipv4' | 'ipv6';
}

function parseEntry(raw: string): ParsedEntry {
  const [addressPart, prefixPart, extra] = raw.split('/');
  const address = normalizeIp(addressPart);
  if (!address || extra !== undefined) {
    throw new Error(`BFF_TRUSTED_PROXIES: "${raw}" is not an IP address or CIDR range`);
  }
  const type = family(address);
  const max = type === 'ipv4' ? 32 : 128;
  if (prefixPart === undefined) return { address, prefix: max, type };
  if (!/^\d{1,3}$/.test(prefixPart) || Number(prefixPart) > max) {
    throw new Error(`BFF_TRUSTED_PROXIES: "${raw}" has an invalid prefix length`);
  }
  const prefix = Number(prefixPart);
  if (prefix === 0) {
    throw new Error(`BFF_TRUSTED_PROXIES: "${raw}" would trust every address`);
  }
  return { address, prefix, type };
}

/** Loopback and private ranges: the only places a same-host or internal proxy can live. */
const INTERNAL = new BlockList();
INTERNAL.addSubnet('127.0.0.0', 8, 'ipv4');
INTERNAL.addSubnet('10.0.0.0', 8, 'ipv4');
INTERNAL.addSubnet('172.16.0.0', 12, 'ipv4');
INTERNAL.addSubnet('192.168.0.0', 16, 'ipv4');
INTERNAL.addSubnet('100.64.0.0', 10, 'ipv4'); // carrier-grade NAT / Tailscale addresses
INTERNAL.addAddress('::1', 'ipv6');
INTERNAL.addSubnet('fc00::', 7, 'ipv6'); // unique local

/** True when a whole configured range lies inside loopback or private space. */
function isInternalRange(entry: ParsedEntry): boolean {
  if (!INTERNAL.check(entry.address, entry.type)) return false;
  // The range must not be wider than the internal block that contains its base address.
  const widest = entry.type === 'ipv4' ? internalPrefixV4(entry.address) : entry.address === '::1' ? 128 : 7;
  return entry.prefix >= widest;
}

function internalPrefixV4(address: string): number {
  const [a, b] = address.split('.').map(Number) as [number, number];
  if (a === 127 || a === 10) return 8;
  if (a === 172) return 12;
  if (a === 192 && b === 168) return 16;
  return 10; // 100.64.0.0/10
}

/**
 * Parses `BFF_TRUSTED_PROXIES` (comma-separated IPs or CIDR ranges).
 * `requireInternal` (production) refuses public addresses: the BFF listens on
 * 127.0.0.1 behind a same-host reverse proxy, so a public "proxy" can only be
 * a misconfiguration that would let that host forge visitor IPs.
 */
export function parseTrustedProxies(value: string, { requireInternal = false } = {}): TrustedProxies {
  const raw = value
    .split(',')
    .map((s) => s.trim())
    .filter(Boolean);
  const list = new BlockList();
  for (const item of raw) {
    if (item === '*') throw new Error('BFF_TRUSTED_PROXIES: "*" is not allowed; list the proxy addresses');
    const entry = parseEntry(item);
    if (requireInternal && !isInternalRange(entry)) {
      throw new Error(`BFF_TRUSTED_PROXIES: "${item}" is not a loopback or private address`);
    }
    if (entry.prefix === (entry.type === 'ipv4' ? 32 : 128)) list.addAddress(entry.address, entry.type);
    else list.addSubnet(entry.address, entry.prefix, entry.type);
  }
  return {
    entries: raw,
    has: (address) => {
      const ip = normalizeIp(address);
      return ip !== null && list.check(ip, family(ip));
    },
  };
}

/**
 * The visitor's IP, or null when the TCP peer itself is unknown.
 *
 * @param peer   The socket's remote address (the machine that connected to the BFF).
 * @param forwardedFor The raw `X-Forwarded-For` value(s) received, if any.
 */
export function resolveClientIp(
  peer: string | undefined | null,
  forwardedFor: string | undefined | null,
  trusted: TrustedProxies,
): string | null {
  const peerIp = normalizeIp(peer);
  if (!peerIp) return null;
  // Not from a configured proxy: the header was written by the client itself.
  if (!trusted.has(peerIp) || !forwardedFor) return peerIp;

  const hops = forwardedFor.split(',');
  let candidate = peerIp;
  // Walk from the closest hop outwards; stop at the first address we do not trust.
  for (let i = hops.length - 1; i >= 0; i--) {
    const hop = normalizeIp(hops[i]);
    // A malformed hop written by a trusted proxy means the chain is not
    // understood: fall back to the peer instead of guessing.
    if (!hop) return peerIp;
    candidate = hop;
    if (!trusted.has(hop)) return hop;
  }
  // Every hop was a trusted proxy (e.g. an internal health check): use the outermost.
  return candidate;
}
