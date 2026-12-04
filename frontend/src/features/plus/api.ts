import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { http } from '@/app/api';
import type { EligibleDiscounts, PlusMembership, PlusPlan, PlusProgram, PlusRequest } from '@/shared/api/types';

/** E43. */
export function usePlusPlans() {
  return useQuery({
    queryKey: ['plus', 'plans'],
    queryFn: ({ signal }) => http.get<{ program: PlusProgram | null; plans: PlusPlan[] }>('plus/plans', { signal }),
  });
}

/** E44. */
export function usePlusMembership() {
  return useQuery({
    queryKey: ['plus', 'membership'],
    queryFn: async ({ signal }) =>
      (await http.get<{ membership: PlusMembership | null }>('plus/membership', { signal })).membership,
  });
}

/** E45. */
export function usePlusRequests() {
  return useQuery({
    queryKey: ['plus', 'requests'],
    queryFn: async ({ signal }) => (await http.get<{ requests: PlusRequest[] }>('plus/requests', { signal })).requests,
  });
}

/** E47. */
export function useEligibleDiscounts() {
  return useQuery({
    queryKey: ['plus', 'eligible'],
    queryFn: ({ signal }) => http.get<EligibleDiscounts>('plus/eligible-discounts', { signal }),
  });
}

export type PlusRequestType = 'new' | 'renew' | 'change' | 'cancel' | 'custom';

/** E46. */
export function useSubmitPlusRequest() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (body: { type: PlusRequestType; plan_id?: number; note?: string }) =>
      http.post<unknown>('plus/requests', body),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ['plus'] }),
  });
}

/** Only server-built WhatsApp links are opened (handoff 04 §9). */
export function safeWhatsappUrl(url: string | null | undefined): string | null {
  if (!url) return null;
  try {
    const parsed = new URL(url);
    return parsed.protocol === 'https:' && parsed.hostname === 'wa.me' ? parsed.toString() : null;
  } catch {
    return null;
  }
}
