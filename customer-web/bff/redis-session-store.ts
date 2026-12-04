import type { SessionRecord, SessionStore } from './session-store';

/**
 * The few Redis commands the store needs. `ioredis` satisfies this
 * interface; tests use an in-memory fake.
 */
export interface RedisLike {
  get(key: string): Promise<string | null>;
  set(key: string, value: string, mode: 'EX', seconds: number): Promise<unknown>;
  del(key: string): Promise<unknown>;
}

const KEY_PREFIX = 'waffrli:web:session:';
const ID_PATTERN = /^[A-Za-z0-9_-]{43}$/;

/**
 * Production session store. Records (which hold the Sanctum token) live only
 * in Redis, never in a cookie, and expire through Redis TTLs. Session ids are
 * validated before use as keys so a forged cookie cannot address other keys.
 *
 * Deployment: Redis must not be reachable from the internet (bind to
 * 127.0.0.1 or a private network, require a password/ACL, and use TLS
 * when it is not on the same host).
 */
export class RedisSessionStore implements SessionStore {
  constructor(
    private readonly redis: RedisLike,
    private readonly prefix: string = KEY_PREFIX,
  ) {}

  private key(id: string): string | null {
    return ID_PATTERN.test(id) ? `${this.prefix}${id}` : null;
  }

  async get(id: string): Promise<SessionRecord | undefined> {
    const key = this.key(id);
    if (!key) return undefined;
    const raw = await this.redis.get(key);
    if (!raw) return undefined;
    try {
      const parsed = JSON.parse(raw) as SessionRecord;
      return parsed && typeof parsed === 'object' && typeof parsed.deviceId === 'string' ? parsed : undefined;
    } catch {
      return undefined;
    }
  }

  async set(id: string, record: SessionRecord, ttlSeconds: number): Promise<void> {
    const key = this.key(id);
    if (!key) throw new Error('Invalid session id');
    await this.redis.set(key, JSON.stringify(record), 'EX', Math.max(1, Math.floor(ttlSeconds)));
  }

  async delete(id: string): Promise<void> {
    const key = this.key(id);
    if (key) await this.redis.del(key);
  }
}
