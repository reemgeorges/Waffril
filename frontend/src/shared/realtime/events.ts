/** Realtime payloads (handoff 04 §12) and de-duplication. Pure, no socket code. */

export interface StatusChangedEvent {
  order_id: number;
  order_number?: string;
  from: string | null;
  status: string;
  status_labels?: { ar?: string; en?: string };
  tracking?: boolean;
  driver_changed?: boolean;
  at: string;
}

/** 2027-01-02: `order.pickup_changed`, a self-pickup order moved (confirmed, new time, ready, collected). */
export interface PickupChangedEvent {
  order_id: number;
  stage: string;
  revision: number;
}

export const pickupKey = (e: PickupChangedEvent): string => `pickup:${e.order_id}:${e.stage}@${e.revision}`;

export interface DriverLocationEvent {
  driver_id: number;
  lat: number | string;
  lng: number | string;
  at: string;
}

export interface NotificationCreatedEvent {
  id: string;
  event?: string | null;
  title?: string | null;
  message?: string | null;
  references?: { order_id?: number; order_number?: string } | null;
}

export const NOTIFICATION_EVENT = 'Illuminate\\Notifications\\Events\\BroadcastNotificationCreated';

export function statusKey(e: StatusChangedEvent): string {
  return `status:${e.order_id}:${e.from ?? ''}>${e.status}@${e.at}`;
}

export function locationKey(orderId: number, e: DriverLocationEvent): string {
  return `loc:${orderId}:${e.driver_id}@${e.at}`;
}

/** Bounded set of recently seen keys: the same event arrives on both channels and after resubscribing. */
export class Deduper {
  private readonly seen = new Set<string>();
  constructor(private readonly max = 500) {}

  /** True the first time a key is seen. */
  first(key: string): boolean {
    if (this.seen.has(key)) return false;
    this.seen.add(key);
    if (this.seen.size > this.max) {
      const oldest = this.seen.values().next().value;
      if (oldest !== undefined) this.seen.delete(oldest);
    }
    return true;
  }
}

/** Order id from `private-order.{id}` (driver.location carries no order id). */
export function orderIdFromChannel(channel: string): number | null {
  const m = /^private-order\.(\d+)$/.exec(channel);
  return m ? Number(m[1]) : null;
}

export function parseCoordinate(value: number | string): number | null {
  const n = typeof value === 'number' ? value : Number.parseFloat(value);
  return Number.isFinite(n) ? n : null;
}
