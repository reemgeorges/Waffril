import { serve } from '@hono/node-server';
import { createBffApp } from './app';
import { loadConfig } from './config';
import { RedisSessionStore } from './redis-session-store';
import { MemorySessionStore, type SessionStore } from './session-store';

const config = loadConfig();

async function createStore(): Promise<SessionStore> {
  if (!config.redisUrl) {
    console.warn('[bff] using the in-memory session store (development only: sessions are lost on restart)');
    return new MemorySessionStore();
  }
  const { Redis } = await import('ioredis');
  const redis = new Redis(config.redisUrl, { maxRetriesPerRequest: 2, enableOfflineQueue: false, lazyConnect: true });
  redis.on('error', (err: Error) => console.error('[bff] redis error', err.name));
  await redis.connect();
  return new RedisSessionStore(redis);
}

const store = await createStore();
const app = createBffApp({ config, store });

const server = serve({ fetch: app.fetch, port: config.port, hostname: config.host }, (info) => {
  console.log(`[bff] listening on http://${config.host}:${info.port} -> ${config.apiOrigin}`);
  console.log(`[bff] session store: ${config.redisUrl ? 'redis' : 'memory (dev)'}`);
  console.log(`[bff] trusted proxies: ${config.trustedProxies.entries.join(', ') || 'none (TCP peer = visitor)'}`);
  console.log(
    `[bff] realtime: ${config.reverb ? `${config.reverb.scheme}://${config.reverb.host}:${config.reverb.port}` : 'not configured (polling only)'}`,
  );
});

// Containers stop with SIGTERM: finish in-flight requests, then exit.
for (const signal of ['SIGTERM', 'SIGINT'] as const) {
  process.once(signal, () => {
    console.log(`[bff] ${signal}: closing`);
    server.close(() => process.exit(0));
    setTimeout(() => process.exit(0), 10_000).unref();
  });
}
