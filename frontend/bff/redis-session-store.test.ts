// @vitest-environment node
import { RedisSessionStore, type RedisLike } from './redis-session-store';
import { newSessionId, type SessionRecord } from './session-store';

class FakeRedis implements RedisLike {
  readonly data = new Map<string, { value: string; ttl: number }>();
  async get(key: string) {
    return this.data.get(key)?.value ?? null;
  }
  async set(key: string, value: string, _mode: 'EX', seconds: number) {
    this.data.set(key, { value, ttl: seconds });
    return 'OK';
  }
  async del(key: string) {
    return this.data.delete(key) ? 1 : 0;
  }
}

const record: SessionRecord = { token: 'secret-token', deviceId: 'web-abc', createdAt: 1, lastSeenAt: 2 };

describe('RedisSessionStore', () => {
  it('stores records under a prefixed key with a TTL and reads them back', async () => {
    const redis = new FakeRedis();
    const store = new RedisSessionStore(redis);
    const id = newSessionId();
    await store.set(id, record, 3600.7);
    const entry = redis.data.get(`waffrli:web:session:${id}`);
    expect(entry?.ttl).toBe(3600);
    expect(await store.get(id)).toEqual(record);
    await store.delete(id);
    expect(await store.get(id)).toBeUndefined();
  });

  it('never uses a malformed id as a key', async () => {
    const redis = new FakeRedis();
    const store = new RedisSessionStore(redis);
    redis.data.set('waffrli:web:session:*', { value: JSON.stringify(record), ttl: 1 });
    expect(await store.get('*')).toBeUndefined();
    expect(await store.get('../other')).toBeUndefined();
    await expect(store.set('short', record, 10)).rejects.toThrow('Invalid session id');
  });

  it('treats corrupt values as no session', async () => {
    const redis = new FakeRedis();
    const store = new RedisSessionStore(redis);
    const id = newSessionId();
    redis.data.set(`waffrli:web:session:${id}`, { value: '{not json', ttl: 1 });
    expect(await store.get(id)).toBeUndefined();
    redis.data.set(`waffrli:web:session:${id}`, { value: '{"token":"x"}', ttl: 1 });
    expect(await store.get(id)).toBeUndefined();
  });
});
