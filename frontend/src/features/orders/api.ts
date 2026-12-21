import { useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { http } from '@/app/api';
import type { Order, Pagination, SavedRating } from '@/shared/api/types';

export const ACTIVE_STATUSES = ['pending', 'accepted', 'assigned', 'picked_up', 'driver_arrived'] as const;
export const isActiveStatus = (status: string) => (ACTIVE_STATUSES as readonly string[]).includes(status);

/** E39 `scope=current|previous`. */
export function useOrders(scope: 'current' | 'previous') {
  return useInfiniteQuery({
    queryKey: ['orders', 'list', scope],
    initialPageParam: 1,
    queryFn: ({ pageParam, signal }) =>
      http.get<{ orders: Order[]; pagination: Pagination }>('orders', {
        signal,
        query: { scope, page: pageParam, per_page: 20 },
      }),
    getNextPageParam: (last) =>
      last.pagination.current_page < last.pagination.last_page ? last.pagination.current_page + 1 : undefined,
  });
}

/** E40. While an order is active it is re-read every 10 s as the realtime fallback (handoff 08 F40: within 10 s). */
export function useOrder(orderId: number, { pollMs }: { pollMs?: number | false } = {}) {
  return useQuery({
    queryKey: ['orders', 'detail', orderId],
    queryFn: async ({ signal }) => (await http.get<{ order: Order }>(`orders/${orderId}`, { signal })).order,
    refetchInterval: (query) => {
      const order = query.state.data;
      if (!order || !isActiveStatus(order.status) || pollMs === false) return false;
      return pollMs ?? 10_000;
    },
    refetchIntervalInBackground: false,
  });
}

/** E41 / E42 / E52 / E53. Each returns the fresh order or rating; the order is re-read after. */
export function useOrderActions(orderId: number) {
  const queryClient = useQueryClient();
  const refresh = async () => {
    await queryClient.invalidateQueries({ queryKey: ['orders'] });
  };
  return {
    cancel: useMutation({
      mutationFn: (note: string | null) =>
        http.post<{ order: Order }>(`orders/${orderId}/cancel`, note ? { note } : {}),
      onSuccess: async (data) => {
        if (data?.order) queryClient.setQueryData(['orders', 'detail', orderId], data.order);
        await refresh();
      },
    }),
    requestCancellation: useMutation({
      mutationFn: (note: string | null) =>
        http.post<unknown>(`orders/${orderId}/cancellation-request`, note ? { note } : {}),
      onSuccess: refresh,
    }),
    rateOrder: useMutation({
      mutationFn: (body: { rating: number; comment: string | null }) =>
        http.put<{ rating: SavedRating }>(`orders/${orderId}/rating`, body),
      onSuccess: refresh,
    }),
    rateDriver: useMutation({
      mutationFn: (body: { rating: number; comment: string | null }) =>
        http.put<{ rating: SavedRating }>(`orders/${orderId}/driver-rating`, body),
      onSuccess: refresh,
    }),
  };
}
