import { useInfiniteQuery, useQuery } from '@tanstack/react-query';
import { http } from '@/app/api';
import type { Pagination, PaymentRecord, RefundRecord, Wallet, WalletTransaction } from '@/shared/api/types';

/** E48. */
export function useWallets() {
  return useQuery({
    queryKey: ['wallet', 'balances'],
    queryFn: async ({ signal }) => (await http.get<{ wallets: Wallet[] }>('wallet', { signal })).wallets,
  });
}

function paged<T>(key: string, path: string, listKey: string, extra: Record<string, string | undefined> = {}) {
  return {
    queryKey: ['wallet', key, extra],
    initialPageParam: 1,
    queryFn: async ({ pageParam, signal }: { pageParam: number; signal: AbortSignal }) => {
      const data = await http.get<Record<string, unknown> & { pagination: Pagination }>(path, {
        signal,
        query: { page: pageParam, per_page: 20, ...extra },
      });
      return { items: (data[listKey] ?? []) as T[], pagination: data.pagination };
    },
    getNextPageParam: (last: { pagination: Pagination }) =>
      last.pagination && last.pagination.current_page < last.pagination.last_page
        ? last.pagination.current_page + 1
        : undefined,
  };
}

/** E49. */
export function useWalletTransactions(currency?: string) {
  return useInfiniteQuery(
    paged<WalletTransaction>('transactions', 'wallet/transactions', 'transactions', { currency }),
  );
}

/** E50. */
export function usePayments() {
  return useInfiniteQuery(paged<PaymentRecord>('payments', 'payments', 'payments'));
}

/** E51. */
export function useRefunds() {
  return useInfiniteQuery(paged<RefundRecord>('refunds', 'refunds', 'refunds'));
}
