import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { http } from '@/app/api';
import { isApiError } from '@/shared/api/errors';
import type { AddCartItemInput, Cart, CheckoutInput, Order } from '@/shared/api/types';
import { useAuth } from '@/shared/auth/AuthProvider';

export const CARTS_KEY = ['carts'] as const;

/** E33. Empty carts are hidden (the server may keep a cart row with no items). */
export function useCarts() {
  const { status } = useAuth();
  return useQuery({
    queryKey: CARTS_KEY,
    enabled: status === 'authenticated',
    queryFn: async ({ signal }) =>
      (await http.get<{ carts: Cart[] }>('carts', { signal })).carts.filter((c) => c.items.length > 0),
  });
}

/** `GET carts/{id}`: re-read right before checkout to catch price/availability changes. */
export async function fetchCart(cartId: number): Promise<Cart> {
  return (await http.get<{ cart: Cart }>(`carts/${cartId}`)).cart;
}

function replaceCart(list: Cart[] | undefined, cart: Cart): Cart[] {
  const others = (list ?? []).filter((c) => c.id !== cart.id);
  return cart.items.length ? [...others, cart].sort((a, b) => a.id - b.id) : others;
}

/** E34–E37. Every mutation returns the server's cart; 404 means it changed elsewhere, so reload. */
export function useCartMutations() {
  const queryClient = useQueryClient();
  const apply = (data: { cart: Cart }) =>
    queryClient.setQueryData<Cart[]>(CARTS_KEY, (list) => replaceCart(list, data.cart));
  const onError = (error: unknown) => {
    if (isApiError(error) && error.status === 404) void queryClient.invalidateQueries({ queryKey: CARTS_KEY });
  };
  return {
    add: useMutation({
      mutationFn: (input: AddCartItemInput) => http.post<{ cart: Cart }>('cart/items', input),
      onSuccess: apply,
      onError,
    }),
    setQuantity: useMutation({
      mutationFn: ({ itemId, quantity }: { itemId: number; quantity: number }) =>
        http.patch<{ cart: Cart }>(`cart/items/${itemId}`, { quantity }),
      onSuccess: apply,
      onError,
    }),
    removeItem: useMutation({
      mutationFn: (itemId: number) => http.delete<{ cart: Cart }>(`cart/items/${itemId}`),
      onSuccess: apply,
      onError,
    }),
    clear: useMutation({
      mutationFn: (cartId: number) => http.delete<null>(`carts/${cartId}`),
      onSuccess: (_d, cartId) =>
        queryClient.setQueryData<Cart[]>(CARTS_KEY, (list) => (list ?? []).filter((c) => c.id !== cartId)),
      onError,
    }),
  };
}

export interface CheckoutResult {
  message?: string;
  replayed: boolean;
  order: Order;
}

/** E38. The caller owns the idempotency key (one per checkout screen, reused on every retry). */
export function useCheckout() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ cartId, input, idempotencyKey }: { cartId: number; input: CheckoutInput; idempotencyKey: string }) =>
      http.post<CheckoutResult>(`carts/${cartId}/checkout`, input, { idempotencyKey }),
    onSuccess: (result) => {
      queryClient.setQueryData(['orders', 'detail', result.order.id], result.order);
      void queryClient.invalidateQueries({ queryKey: CARTS_KEY });
      void queryClient.invalidateQueries({ queryKey: ['wallet'] });
      void queryClient.invalidateQueries({ queryKey: ['orders'] });
      void queryClient.invalidateQueries({ queryKey: ['plus'] });
    },
  });
}

/**
 * Blocker order mirrors the backend (handoff 02 F29): empty → unavailable item
 * → no preview/issue → delivery not covered → below minimum order.
 */
export type CartBlocker = 'empty' | 'unavailable' | 'issue' | 'notCovered' | 'minOrder' | null;

export function cartBlocker(cart: Cart): CartBlocker {
  if (!cart.items.length) return 'empty';
  if (cart.items.some((i) => !i.is_available)) return 'unavailable';
  if (!cart.preview || cart.issue) return 'issue';
  if (!cart.preview.delivery_covered) return 'notCovered';
  if (cart.preview.meets_min_order === false) return 'minOrder';
  return null;
}

/** The total the customer is shown for a free-delivery choice (server values only). */
export function quotedTotal(cart: Cart, useFreeDelivery: boolean): string | null {
  const p = cart.preview;
  if (!p) return null;
  if (p.free_delivery_available && !useFreeDelivery && p.without_free_delivery) return p.without_free_delivery.total;
  if (p.free_delivery_available && useFreeDelivery && p.with_free_delivery) return p.with_free_delivery.total;
  return p.total;
}
