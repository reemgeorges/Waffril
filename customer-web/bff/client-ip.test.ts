// @vitest-environment node
import { normalizeIp, parseTrustedProxies, resolveClientIp } from './client-ip';

const none = parseTrustedProxies('');
const loopback = parseTrustedProxies('127.0.0.1,::1');

describe('normalizeIp', () => {
  it('accepts IPv4 and IPv6, unwraps IPv4-mapped IPv6 and drops zone ids', () => {
    expect(normalizeIp(' 198.51.100.20 ')).toBe('198.51.100.20');
    expect(normalizeIp('::ffff:127.0.0.1')).toBe('127.0.0.1');
    expect(normalizeIp('2001:DB8::1')).toBe('2001:db8::1');
    expect(normalizeIp('fe80::1%eth0')).toBe('fe80::1');
  });

  it('rejects anything that is not a bare IP address', () => {
    for (const bad of [
      '',
      'unknown',
      '198.51.100.20:443',
      '[2001:db8::1]',
      '[2001:db8::1]:443',
      '999.1.1.1',
      'a.b.c.d',
    ]) {
      expect(normalizeIp(bad)).toBeNull();
    }
    expect(normalizeIp(undefined)).toBeNull();
  });
});

describe('parseTrustedProxies', () => {
  it('matches exact addresses and CIDR ranges, including IPv4-mapped peers', () => {
    const t = parseTrustedProxies('127.0.0.1, 10.0.0.0/8 ,fd00::/8');
    expect(t.has('127.0.0.1')).toBe(true);
    expect(t.has('::ffff:127.0.0.1')).toBe(true);
    expect(t.has('10.20.30.40')).toBe(true);
    expect(t.has('fd12::5')).toBe(true);
    expect(t.has('127.0.0.2')).toBe(false);
    expect(t.has('11.0.0.1')).toBe(false);
    expect(t.has('not-an-ip')).toBe(false);
    expect(t.entries).toEqual(['127.0.0.1', '10.0.0.0/8', 'fd00::/8']);
  });

  it('refuses wildcards, catch-all ranges and malformed entries', () => {
    for (const bad of ['*', '0.0.0.0/0', '::/0', '10.0.0.0/33', '10.0.0.0/x', 'proxy.local', '10.0.0.1/8/1']) {
      expect(() => parseTrustedProxies(bad)).toThrow(/BFF_TRUSTED_PROXIES/);
    }
  });

  it('in production mode accepts only loopback and private ranges', () => {
    const ok = ['127.0.0.1', '::1', '10.1.2.3', '172.16.0.0/12', '192.168.1.0/24', '100.64.0.0/10', 'fd00::/8'];
    for (const value of ok) expect(() => parseTrustedProxies(value, { requireInternal: true })).not.toThrow();
    const bad = ['203.0.113.10', '8.8.8.8/32', '10.0.0.0/4', '172.0.0.0/8', '2001:db8::1', '::1/64'];
    for (const value of bad) {
      expect(() => parseTrustedProxies(value, { requireInternal: true })).toThrow(/loopback or private/);
    }
  });
});

describe('resolveClientIp', () => {
  it('returns the TCP peer when no proxy is trusted, whatever the header says', () => {
    expect(resolveClientIp('198.51.100.20', '203.0.113.7', none)).toBe('198.51.100.20');
    expect(resolveClientIp('127.0.0.1', '203.0.113.7', none)).toBe('127.0.0.1');
  });

  it('ignores the header from an untrusted peer even when it names a trusted address', () => {
    expect(resolveClientIp('198.51.100.20', '127.0.0.1', loopback)).toBe('198.51.100.20');
  });

  it('takes the rightmost untrusted hop from a trusted proxy', () => {
    expect(resolveClientIp('127.0.0.1', '198.51.100.20', loopback)).toBe('198.51.100.20');
    // Spoofed entries on the left are ignored.
    expect(resolveClientIp('127.0.0.1', '203.0.113.7, 10.9.9.9, 198.51.100.20', loopback)).toBe('198.51.100.20');
    // Multiple header lines arrive joined with ", ".
    expect(resolveClientIp('::1', '203.0.113.7, 198.51.100.20', loopback)).toBe('198.51.100.20');
  });

  it('skips every trusted hop in a multi-proxy chain', () => {
    const chain = parseTrustedProxies('127.0.0.1,10.0.0.0/8');
    expect(resolveClientIp('127.0.0.1', '203.0.113.7, 198.51.100.20, 10.0.0.5', chain)).toBe('198.51.100.20');
  });

  it('falls back to the peer on an empty or malformed chain instead of guessing', () => {
    expect(resolveClientIp('127.0.0.1', '', loopback)).toBe('127.0.0.1');
    expect(resolveClientIp('127.0.0.1', undefined, loopback)).toBe('127.0.0.1');
    expect(resolveClientIp('127.0.0.1', '198.51.100.20:5555', loopback)).toBe('127.0.0.1');
    expect(resolveClientIp('127.0.0.1', '198.51.100.20, garbage', loopback)).toBe('127.0.0.1');
    // Garbage further left than the first untrusted hop is never reached.
    expect(resolveClientIp('127.0.0.1', 'garbage, 198.51.100.20', loopback)).toBe('198.51.100.20');
  });

  it('uses the outermost hop when every hop is a trusted proxy', () => {
    expect(resolveClientIp('127.0.0.1', '127.0.0.1', loopback)).toBe('127.0.0.1');
  });

  it('returns null when the peer address is unknown', () => {
    expect(resolveClientIp(undefined, '198.51.100.20', loopback)).toBeNull();
  });

  it('accepts IPv6 visitors', () => {
    expect(resolveClientIp('127.0.0.1', '2001:db8::7', loopback)).toBe('2001:db8::7');
  });
});
