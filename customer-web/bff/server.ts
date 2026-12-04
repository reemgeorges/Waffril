import { serve } from '@hono/node-server';
import { createBffApp } from './app';
import { loadConfig } from './config';
import { MemorySessionStore } from './session-store';

const config = loadConfig();

if (process.env.NODE_ENV === 'production') {
  // M0 ships only the in-memory store. A shared store (e.g. Redis) is an M1+
  // hosting decision; refuse to run production with sessions that vanish on restart.
  throw new Error('The BFF production session store is not configured yet (in-memory store is dev-only).');
}

const app = createBffApp({ config, store: new MemorySessionStore() });

serve({ fetch: app.fetch, port: config.port, hostname: '127.0.0.1' }, (info) => {
  console.log(`[bff] listening on http://127.0.0.1:${info.port} -> ${config.apiOrigin} (dev)`);
  console.log(`[bff] trusted proxies: ${config.trustedProxies.entries.join(', ') || 'none (TCP peer = visitor)'}`);
});
