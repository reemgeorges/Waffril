import { randomBytes } from 'node:crypto';

/**
 * Server-side session record. The Laravel Sanctum token lives ONLY here,
 * never in a cookie value, response body or log line.
 */
export interface SessionRecord {
  /** Sanctum bearer token once signed in. */
  token?: string;
  /** Short-lived registration token after OTP verify for a new customer. */
  registrationToken?: string;
  registrationExpiresAt?: number;
  /** Stable per-browser device id sent to Laravel (one active device per customer). */
  deviceId: string;
  createdAt: number;
  lastSeenAt: number;
}

/**
 * Storage interface so production can use Redis (or similar) without code
 * changes in the request handlers. Implementations must be safe for
 * concurrent use and must expire records on their own.
 */
export interface SessionStore {
  get(id: string): Promise<SessionRecord | undefined>;
  set(id: string, record: SessionRecord, ttlSeconds: number): Promise<void>;
  delete(id: string): Promise<void>;
}

/** 256-bit url-safe random id. */
export function newSessionId(): string {
  return randomBytes(32).toString('base64url');
}

export function newDeviceId(): string {
  return `web-${randomBytes(16).toString('hex')}`;
}

/**
 * In-memory store for development and tests ONLY: sessions are lost on
 * restart and not shared between processes.
 */
export class MemorySessionStore implements SessionStore {
  private readonly records = new Map<string, { record: SessionRecord; expiresAt: number }>();

  constructor(private readonly now: () => number = Date.now) {}

  async get(id: string): Promise<SessionRecord | undefined> {
    const entry = this.records.get(id);
    if (!entry) return undefined;
    if (entry.expiresAt <= this.now()) {
      this.records.delete(id);
      return undefined;
    }
    return entry.record;
  }

  async set(id: string, record: SessionRecord, ttlSeconds: number): Promise<void> {
    this.records.set(id, { record, expiresAt: this.now() + ttlSeconds * 1000 });
  }

  async delete(id: string): Promise<void> {
    this.records.delete(id);
  }

  get size(): number {
    return this.records.size;
  }
}
