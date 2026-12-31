import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { http } from '@/app/api';
import { isApiError } from '@/shared/api/errors';
import type { AddCartItemInput, Cart, CheckoutInput, FulfillmentMethod, Order } from '@/shared/api/types';
import { useAuth } from '@/shared/auth/AuthProvider';
import { submitCheckout } from './attempts';

export const CARTS_KEY = ['carts'] as const;

/** E33. Empty carts are hidden (the server may keep a cart row with no items). */
export function useCarts() {
  const { status } = useAuth();
  return useQuery({
    queryKey: CARTS_KEY,
    enabled: status === 'authenticated',
    queryFn: ({ signal }) => fetchCarts(signal),
  });
}

export async function fetchCarts(signal?: AbortSignal): Promise<Cart[]> {
  const { carts } = await http.get<{ carts: Cart[] }>('carts', signal ? { signal } : {});
  return carts.filter((c) => cartLineCount(c) > 0);
}

/** `GET carts/{id}`: re-read right before checkout to catch price/availability changes. */
export async function fetchCart(cartId: number): Promise<Cart> {
  return (await http.get<{ cart: Cart }>(`carts/${cartId}`)).cart;
}

function replaceCart(list: Cart[] | undefined, cart: Cart): Cart[] {
  const others = (list ?? []).filter((c) => c.id !== cart.id);
  return cartLineCount(cart) ? [...others, cart].sort((a, b) => a.id - b.id) : others;
}

/** Product and package lines of a cart (2026-12-23: a cart may hold packages only). */
export function cartLineCount(cart: Cart): number {
  return cart.items.length + (cart.packages?.length ?? 0);
}

/** Units in a cart: product quantities plus package quantities. */
export function cartUnits(cart: Cart): number {
  return cart.items.reduce((n, i) => n + i.quantity, 0) + (cart.packages ?? []).reduce((n, p) => n + p.quantity, 0);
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
    addPackage: useMutation({
      mutationFn: (input: { branch_id: number; package_id: number; quantity: number; notes?: string }) =>
        http.post<{ cart: Cart }>('cart/packages', input),
      onSuccess: apply,
      onError,
    }),
    setPackageQuantity: useMutation({
      mutationFn: ({ lineId, quantity }: { lineId: number; quantity: number }) =>
        http.patch<{ cart: Cart }>(`cart/packages/${lineId}`, { quantity }),
      onSuccess: apply,
      onError,
    }),
    removePackage: useMutation({
      mutationFn: (lineId: number) => http.delete<{ cart: Cart }>(`cart/packages/${lineId}`),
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

/** E38. The caller owns the idempotency key; an unknown result is kept and settled later (attempts.ts). */
export function useCheckout() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (args: { cartId: number; input: CheckoutInput; idempotencyKey: string; storeName: string }) =>
      submitCheckout(args),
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
export type CartBlocker = 'empty' | 'unavailable' | 'noMethod' | 'issue' | 'notCovered' | 'minOrder' | null;

/** Ways this cart can be handed over; an older server knows delivery only. */
export function cartMethods(cart: Cart): FulfillmentMethod[] {
  return cart.fulfillment?.methods ?? ['delivery'];
}

/**
 * What is shown before the customer chose: delivery where there is one, also when it is not
 * possible (the page then suggests collecting it). Nothing is switched silently, as in the app.
 */
export function defaultMethod(cart: Cart): FulfillmentMethod {
  return cartMethods(cart)[0] ?? 'delivery';
}

/** It cannot be delivered to this address, but it can be collected. */
export function onlyPickupPossible(cart: Cart): boolean {
  return (
    cartMethods(cart).length > 1 &&
    cartBlocker(cart, 'delivery') === 'notCovered' &&
    cartBlocker(cart, 'pickup') === null
  );
}

/** What blocks every way of ordering this cart; null while one way is open. */
export function anyMethodBlocker(cart: Cart): CartBlocker {
  const first = cartBlocker(cart, defaultMethod(cart));
  return first && cartMethods(cart).some((m) => cartBlocker(cart, m) === null) ? null : first;
}

export function cartBlocker(cart: Cart, method: FulfillmentMethod = 'delivery'): CartBlocker {
  if (!cartLineCount(cart)) return 'empty';
  if (cart.items.some((i) => !i.is_available) || (cart.packages ?? []).some((p) => !p.is_available))
    return 'unavailable';
  if (cart.fulfillment && !cartMethods(cart).length) return 'noMethod';
  if (!cart.preview || cart.issue || !cartMethods(cart).includes(method)) return 'issue';
  if (method === 'pickup') {
    const quote = cart.fulfillment?.pickup?.quote;
    if (!quote) return 'issue';
    return quote.meets_min_order ? null : 'minOrder';
  }
  if (!cart.preview.delivery_covered) return 'notCovered';
  if (cart.preview.meets_min_order === false) return 'minOrder';
  return null;
}

/** The total the customer is shown for a free-delivery choice (server values only). */
export function quotedTotal(
  cart: Cart,
  useFreeDelivery: boolean,
  method: FulfillmentMethod = 'delivery',
): string | null {
  if (method === 'pickup') return cart.fulfillment?.pickup?.quote?.total ?? null;
  const p = cart.preview;
  if (!p) return null;
  if (p.free_delivery_available && !useFreeDelivery && p.without_free_delivery) return p.without_free_delivery.total;
  if (p.free_delivery_available && useFreeDelivery && p.with_free_delivery) return p.with_free_delivery.total;
  return p.total;
}
