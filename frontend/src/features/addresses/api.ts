import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { http } from '@/app/api';
import { isApiError } from '@/shared/api/errors';
import type { Address, City } from '@/shared/api/types';
import { invalidateCustomerScope } from '../account/api';

export const ADDRESSES_KEY = ['addresses'] as const;

export interface AddressInput {
  label: string | null;
  address_line: string | null;
  details: string | null;
  lat: number;
  lng: number;
  is_default: boolean;
}

/** E16 (default first). */
export function useAddresses() {
  return useQuery({
    queryKey: ADDRESSES_KEY,
    queryFn: async ({ signal }) => (await http.get<{ addresses: Address[] }>('addresses', { signal })).addresses,
  });
}

/** E14. */
export function useCities() {
  return useQuery({
    queryKey: ['cities'],
    staleTime: 10 * 60_000,
    queryFn: async ({ signal }) => (await http.get<{ cities: City[] }>('cities', { signal })).cities,
  });
}

/** E15: the served city for a point, or null when the point is outside every city (404). */
export async function detectCity(lat: number, lng: number, signal?: AbortSignal): Promise<City | null> {
  try {
    const data = await http.post<{ city: City }>('cities/detect', { lat, lng }, signal ? { signal } : {});
    return data.city;
  } catch (error) {
    if (isApiError(error) && error.status === 404) return null;
    throw error;
  }
}

/**
 * The default address decides the catalog city, prices and delivery fees, so
 * any address change refetches every customer-scoped query.
 */
export function useAddressMutations() {
  const queryClient = useQueryClient();
  const refresh = () => invalidateCustomerScope(queryClient);
  return {
    create: useMutation({
      mutationFn: (input: AddressInput) => http.post<{ address: Address }>('addresses', input),
      onSuccess: refresh,
    }),
    update: useMutation({
      mutationFn: ({ id, input }: { id: number; input: Partial<AddressInput> }) =>
        http.patch<{ address: Address }>(`addresses/${id}`, input),
      onSuccess: refresh,
    }),
    remove: useMutation({ mutationFn: (id: number) => http.delete<null>(`addresses/${id}`), onSuccess: refresh }),
    makeDefault: useMutation({
      mutationFn: (id: number) => http.post<{ address: Address }>(`addresses/${id}/default`),
      onSuccess: refresh,
    }),
  };
}
