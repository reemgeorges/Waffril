import { useQuery, useQueryClient } from '@tanstack/react-query';
import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import type Pusher from 'pusher-js';
import type { Channel } from 'pusher-js';
import { http } from '@/app/api';
import { useMe } from '@/features/account/api';
import { getCsrfToken } from '../auth/auth-client';
import { useAuth } from '../auth/AuthProvider';
import {
  Deduper,
  locationKey,
  NOTIFICATION_EVENT,
  pickupKey,
  statusKey,
  type DriverLocationEvent,
  type NotificationCreatedEvent,
  type PickupChangedEvent,
  type StatusChangedEvent,
} from './events';

/**
 * Reverb (Pusher protocol 7) for live order updates (F40/F52).
 *
 * - Private channels are authorized through the BFF (`POST broadcasting/auth`,
 *   form-encoded, CSRF-protected); the browser never holds the bearer token.
 * - Connected only while the page is visible; after every (re)connect the
 *   REST state is re-read, because events may have been missed.
 * - When Reverb is not configured or unreachable, pages fall back to polling
 *   (useOrder re-reads an active order every 10 s (60 s while live); the unread count every 60 s).
 */
export type LiveStatus = 'off' | 'connecting' | 'live' | 'reconnecting';

interface ReverbConfig {
  key: string;
  host: string;
  port: number;
  scheme: 'https' | 'http';
}

interface OrderHandlers {
  onStatus?: (e: StatusChangedEvent) => void;
  onLocation?: (e: DriverLocationEvent) => void;
}

interface RealtimeValue {
  status: LiveStatus;
  configured: boolean;
  /** Joins `private-order.{id}`; returns the leave function. */
  watchOrder: (orderId: number, handlers: OrderHandlers) => () => void;
  /** Called for each new in-app notification (toast). */
  onNotification: (listener: (n: NotificationCreatedEvent) => void) => () => void;
}

const RealtimeContext = createContext<RealtimeValue | null>(null);

async function authorize(socketId: string, channelName: string): Promise<{ auth: string }> {
  const res = await fetch('/api/v1/customer/broadcasting/auth', {
    method: 'POST',
    credentials: 'same-origin',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/x-www-form-urlencoded',
      'X-CSRF-Token': getCsrfToken() ?? '',
    },
    body: new URLSearchParams({ socket_id: socketId, channel_name: channelName }).toString(),
  });
  const body: unknown = await res.json().catch(() => null);
  if (!res.ok || !body || typeof (body as { auth?: unknown }).auth !== 'string') {
    throw new Error(`broadcast auth refused (${res.status})`);
  }
  return { auth: (body as { auth: string }).auth };
}

function useVisible(): boolean {
  const [visible, setVisible] = useState(
    () => typeof document === 'undefined' || document.visibilityState !== 'hidden',
  );
  useEffect(() => {
    const onChange = () => setVisible(document.visibilityState !== 'hidden');
    document.addEventListener('visibilitychange', onChange);
    return () => document.removeEventListener('visibilitychange', onChange);
  }, []);
  return visible;
}

export function RealtimeProvider({ children }: { children: ReactNode }) {
  const { status: authStatus } = useAuth();
  const me = useMe();
  const queryClient = useQueryClient();
  const visible = useVisible();
  const config = useQuery({
    queryKey: ['public', 'bff-config'],
    staleTime: Infinity,
    queryFn: async () => (await http.bff<{ reverb: ReverbConfig | null }>('GET', 'config')).reverb,
  });
  const reverb = config.data ?? null;
  const userId = authStatus === 'authenticated' ? (me.data?.id ?? null) : null;

  const [status, setStatus] = useState<LiveStatus>('off');
  const [pusher, setPusher] = useState<Pusher | null>(null);
  const dedupe = useRef(new Deduper());
  const notificationListeners = useRef(new Set<(n: NotificationCreatedEvent) => void>());

  useEffect(() => {
    if (!reverb || !userId || !visible) return;
    let cancelled = false;
    let instance: Pusher | null = null;
    let everConnected = false;
    setStatus('connecting');

    void import('pusher-js').then(({ default: PusherCtor }) => {
      if (cancelled) return;
      instance = new PusherCtor(reverb.key, {
        cluster: '',
        wsHost: reverb.host,
        wsPort: reverb.port,
        wssPort: reverb.port,
        forceTLS: reverb.scheme === 'https',
        enabledTransports: ['ws', 'wss'],
        disableStats: true,
        channelAuthorization: {
          transport: 'ajax',
          endpoint: '/api/v1/customer/broadcasting/auth',
          customHandler: ({ socketId, channelName }, callback) => {
            authorize(socketId, channelName).then(
              (data) => callback(null, data),
              (error: Error) => callback(error, null),
            );
          },
        },
      });
      instance.connection.bind('state_change', ({ current }: { current: string }) => {
        if (current === 'connected') {
          setStatus('live');
          if (everConnected) {
            // Events may have been missed while disconnected: re-read REST state.
            void queryClient.invalidateQueries({ queryKey: ['orders'] });
            void queryClient.invalidateQueries({ queryKey: ['notifications'] });
          }
          everConnected = true;
        } else if (current === 'connecting') {
          setStatus(everConnected ? 'reconnecting' : 'connecting');
        } else if (current === 'unavailable' || current === 'failed' || current === 'disconnected') {
          setStatus(current === 'unavailable' && everConnected ? 'reconnecting' : 'off');
        }
      });
      const user: Channel = instance.subscribe(`private-user.${userId}`);
      user.bind('order.status_changed', (e: StatusChangedEvent) => {
        if (!dedupe.current.first(statusKey(e))) return;
        void queryClient.invalidateQueries({ queryKey: ['orders'] });
      });
      user.bind('order.pickup_changed', (e: PickupChangedEvent) => {
        if (!dedupe.current.first(pickupKey(e))) return;
        void queryClient.invalidateQueries({ queryKey: ['orders'] });
      });
      user.bind(NOTIFICATION_EVENT, (n: NotificationCreatedEvent) => {
        if (!dedupe.current.first(`notification:${n.id}`)) return;
        void queryClient.invalidateQueries({ queryKey: ['notifications'] });
        notificationListeners.current.forEach((l) => l(n));
      });
      setPusher(instance);
    });

    return () => {
      cancelled = true;
      instance?.disconnect();
      setPusher(null);
      setStatus('off');
    };
  }, [reverb, userId, visible, queryClient]);

  const watchOrder = useCallback<RealtimeValue['watchOrder']>(
    (orderId, handlers) => {
      if (!pusher) return () => {};
      const name = `private-order.${orderId}`;
      const channel = pusher.subscribe(name);
      const onStatus = (e: StatusChangedEvent) => {
        if (!dedupe.current.first(`order-ch:${statusKey(e)}`)) return;
        handlers.onStatus?.(e);
      };
      const onLocation = (e: DriverLocationEvent) => {
        if (!dedupe.current.first(locationKey(orderId, e))) return;
        handlers.onLocation?.(e);
      };
      channel.bind('order.status_changed', onStatus);
      channel.bind('driver.location', onLocation);
      return () => {
        channel.unbind('order.status_changed', onStatus);
        channel.unbind('driver.location', onLocation);
        pusher.unsubscribe(name);
      };
    },
    [pusher],
  );

  const onNotification = useCallback<RealtimeValue['onNotification']>((listener) => {
    notificationListeners.current.add(listener);
    return () => notificationListeners.current.delete(listener);
  }, []);

  const value = useMemo(
    () => ({ status, configured: Boolean(reverb), watchOrder, onNotification }),
    [status, reverb, watchOrder, onNotification],
  );
  return <RealtimeContext.Provider value={value}>{children}</RealtimeContext.Provider>;
}

// eslint-disable-next-line react-refresh/only-export-components
export function useRealtime(): RealtimeValue {
  const ctx = useContext(RealtimeContext);
  if (!ctx) throw new Error('useRealtime must be used inside RealtimeProvider');
  return ctx;
}
