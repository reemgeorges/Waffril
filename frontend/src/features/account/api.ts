import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { http } from '@/app/api';
import type { Currency, CustomerContext, Profile } from '@/shared/api/types';
import { useAuth } from '@/shared/auth/AuthProvider';

export const ME_KEY = ['me'] as const;
export const CONTEXT_KEY = ['context'] as const;

/** E07 `GET me`. */
export function useMe() {
  const { status } = useAuth();
  return useQuery({
    queryKey: ME_KEY,
    enabled: status === 'authenticated',
    queryFn: async ({ signal }) => (await http.get<{ user: Profile }>('me', { signal })).user,
  });
}

/** `GET context`: selected address, delivery city and currencies (catalog scope). */
export function useCustomerContext() {
  const { status } = useAuth();
  return useQuery({
    queryKey: CONTEXT_KEY,
    enabled: status === 'authenticated',
    queryFn: ({ signal }) => http.get<CustomerContext>('context', { signal }),
  });
}

export interface ProfilePatch {
  first_name?: string;
  last_name?: string;
  email?: string | null;
  language?: 'ar' | 'en';
  display_currency_id?: number | null;
}

/** Everything priced or scoped by the profile (currency, address) is refetched after a change. */
export function invalidateCustomerScope(queryClient: ReturnType<typeof useQueryClient>) {
  return queryClient.invalidateQueries({
    predicate: (q) => q.queryKey[0] !== 'public' && q.queryKey[0] !== 'bff',
  });
}

/** E08 `PATCH me` (only changed keys). */
export function useUpdateProfile() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (patch: ProfilePatch) => http.patch<{ user: Profile }>('me', patch),
    onSuccess: async (data, patch) => {
      queryClient.setQueryData(ME_KEY, data.user);
      if ('display_currency_id' in patch) await invalidateCustomerScope(queryClient);
    },
  });
}

/** E09 / E10 avatar. */
export function useAvatar() {
  const queryClient = useQueryClient();
  const upload = useMutation({
    mutationFn: (file: File) => {
      const form = new FormData();
      form.set('avatar', file);
      return http.post<{ user: Profile }>('me/avatar', form);
    },
    onSuccess: (data) => queryClient.setQueryData(ME_KEY, data.user),
  });
  const remove = useMutation({
    mutationFn: () => http.delete<{ user: Profile }>('me/avatar'),
    onSuccess: (data) => queryClient.setQueryData(ME_KEY, data.user),
  });
  return { upload, remove };
}

/** E11 / E12 email verification. */
export function useEmailVerification() {
  const queryClient = useQueryClient();
  const send = useMutation({ mutationFn: () => http.post<unknown>('me/email/verification') });
  const verify = useMutation({
    mutationFn: (code: string) => http.post<{ user: Profile }>('me/email/verify', { code }),
    onSuccess: (data) => queryClient.setQueryData(ME_KEY, data.user),
  });
  return { send, verify };
}

/** E13 `GET currencies`. */
export function useCurrencies() {
  return useQuery({
    queryKey: ['currencies'],
    staleTime: 10 * 60_000,
    queryFn: async ({ signal }) => (await http.get<{ currencies: Currency[] }>('currencies', { signal })).currencies,
  });
}
