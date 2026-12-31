import { useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { http } from '@/app/api';
import type { AppNotification, Pagination } from '@/shared/api/types';
import { useAuth } from '@/shared/auth/AuthProvider';

export const UNREAD_KEY = ['notifications', 'unread'] as const;

/** E55. Polled every 60 s while visible (web has no push; realtime refreshes it sooner). */
export function useUnreadCount() {
  const { status } = useAuth();
  return useQuery({
    queryKey: UNREAD_KEY,
    enabled: status === 'authenticated',
    refetchInterval: 60_000,
    queryFn: async ({ signal }) =>
      (await http.get<{ unread_count: number }>('notifications/unread-count', { signal })).unread_count,
  });
}

/** E54. */
export function useNotifications() {
  return useInfiniteQuery({
    queryKey: ['notifications', 'list'],
    initialPageParam: 1,
    queryFn: ({ pageParam, signal }) =>
      http.get<{ notifications: AppNotification[]; pagination: Pagination; unread_count?: number }>('notifications', {
        signal,
        query: { page: pageParam, per_page: 20 },
      }),
    getNextPageParam: (last) =>
      last.pagination.current_page < last.pagination.last_page ? last.pagination.current_page + 1 : undefined,
  });
}

/** E56 (explicit ids or all) and E57. Opening the inbox never marks anything silently. */
export function useMarkRead() {
  const queryClient = useQueryClient();
  const refresh = () => queryClient.invalidateQueries({ queryKey: ['notifications'] });
  return {
    many: useMutation({
      mutationFn: (ids?: string[]) => http.post<{ marked: number }>('notifications/read', ids ? { ids } : {}),
      onSuccess: refresh,
    }),
    one: useMutation({ mutationFn: (id: string) => http.post<null>(`notifications/${id}/read`), onSuccess: refresh }),
  };
}

/** Route for a notification by event (unknown events open the inbox only). */
export function notificationTarget(n: AppNotification): string | null {
  const event = n.event ?? '';
  const orderId = typeof n.references?.order_id === 'number' ? n.references.order_id : null;
  if (event.startsWith('order.') && orderId) return `/orders/${orderId}`;
  if (event.startsWith('order.')) return '/orders';
  if (event.startsWith('plus.')) return '/plus';
  return null;
}

/** Which icon a notification carries, as in the app: an order, PLUS, or anything else. */
export function notificationKind(n: AppNotification): 'order' | 'plus' | 'general' {
  const event = n.event ?? '';
  if (n.references?.order_id || event.startsWith('order.')) return 'order';
  return event.startsWith('plus.') || (n.type ?? '').includes('plus') ? 'plus' : 'general';
}
