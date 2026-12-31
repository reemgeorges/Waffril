import Big from 'big.js';
import { useSyncExternalStore } from 'react';
import { http } from '@/app/api';
import { isApiError } from '@/shared/api/errors';
import type { Cart, CheckoutInput, Order } from '@/shared/api/types';
import type { CheckoutResult } from './api';

/**
 * Checkouts whose answer never arrived (the app's checkout_attempts.dart). The request is kept with
 * its Idempotency-Key, in this browser only, and repeated exactly as it was: when the server had
 * placed the order, the replay returns that order; it can never be placed twice.
 *
 * Nothing about prices is concluded here. Kept for at most 7 days, only for the account that sent
 * it, and erased when the customer signs out.
 */
export interface CheckoutAttempt {
  cartId: number;
  key: string;
  input: CheckoutInput;
  storeName: string;
  sentAt: number;
  firstSentAt: number;
}

export interface ExpiredCheckout {
  cartId: number;
  storeName: string;
  at: number;
  /** The one order that fits (time, store, total); never certain, so it is only suggested. */
  maybe: Order | null;
}

interface State {
  unknown: Record<number, CheckoutAttempt>;
  found: { cartId: number; order: Order }[];
  expired: ExpiredCheckout[];
}

const STORAGE_KEY = 'waffrli.checkoutAttempts';
const LONGEST_KEPT = 7 * 24 * 60 * 60_000;
/** The server answers or gives up well before: an open cart after this was not ordered. */
const SETTLED_AFTER = 2 * 60_000;
const CLOCK_ERROR = 5 * 60_000;

const EMPTY: State = { unknown: {}, found: [], expired: [] };
let state: State = EMPTY;
let owner: number | null = null;
let recovering: Promise<void> | null = null;
const running = new Map<number, Promise<CheckoutResult>>();
/** Old attempts the customer has not been told about yet. */
let untold: CheckoutAttempt[] = [];
const listeners = new Set<() => void>();

function set(next: Partial<State>) {
  state = { ...state, ...next };
  listeners.forEach((l) => l());
}

/** True when the order may have been placed although no usable answer came back. */
export function isResultUnknown(error: unknown): boolean {
  if (!isApiError(error)) return true;
  if (error.kind === 'network' || error.kind === 'server') return true;
  return error.code === null && [408, 425, 503].includes(error.status ?? 0);
}

/** Refused before the checkout was read (session, CSRF, too many requests): says nothing about an earlier try. */
function notProcessed(error: unknown): boolean {
  return isApiError(error) && [401, 429].includes(error.status ?? 0);
}

function readStored(): { owner: number; attempts: CheckoutAttempt[] } | null {
  try {
    const json = JSON.parse(localStorage.getItem(STORAGE_KEY) ?? 'null') as {
      owner?: unknown;
      attempts?: unknown;
    } | null;
    if (!json || typeof json.owner !== 'number' || !Array.isArray(json.attempts)) return null;
    const attempts = (json.attempts as Partial<CheckoutAttempt>[]).filter(
      (a): a is CheckoutAttempt =>
        typeof a?.cartId === 'number' &&
        typeof a.key === 'string' &&
        typeof a.sentAt === 'number' &&
        typeof a.firstSentAt === 'number' &&
        typeof a.input === 'object' &&
        a.input !== null,
    );
    return { owner: json.owner, attempts };
  } catch {
    return null;
  }
}

/** Changes one cart's stored attempt and leaves the others (another tab's too) as they are. */
function store(cartId: number, attempt: CheckoutAttempt | null) {
  if (owner === null) return;
  try {
    const saved = readStored();
    const others = saved?.owner === owner ? saved.attempts.filter((a) => a.cartId !== cartId) : [];
    const attempts = attempt ? [...others, attempt] : others;
    if (attempts.length) localStorage.setItem(STORAGE_KEY, JSON.stringify({ owner, attempts }));
    else localStorage.removeItem(STORAGE_KEY);
  } catch {
    // Storage refused (private mode): the attempt still lives in this tab.
  }
}

function keep(attempt: CheckoutAttempt) {
  store(attempt.cartId, attempt);
  set({ unknown: { ...state.unknown, [attempt.cartId]: attempt } });
}

function forget(cartId: number) {
  store(cartId, null);
  if (!(cartId in state.unknown)) return;
  set({ unknown: Object.fromEntries(Object.entries(state.unknown).filter(([id]) => Number(id) !== cartId)) });
}

/** Reads what this account left behind; another account's attempts are erased, never sent. */
export function loadAttempts(userId: number) {
  if (owner === userId) return;
  if (owner !== null) reset();
  owner = userId;
  const saved = readStored();
  if (!saved) return;
  if (saved.owner !== userId) {
    localStorage.removeItem(STORAGE_KEY);
    return;
  }
  const unknown: State['unknown'] = {};
  for (const a of saved.attempts) unknown[a.cartId] = a;
  set({ unknown: { ...unknown, ...state.unknown } });
}

function reset() {
  owner = null;
  untold = [];
  running.clear();
  recovering = null;
  set(EMPTY);
}

/** The customer signed out (or deleted the account): nothing of theirs stays in the browser. */
export function eraseAttempts() {
  reset();
  try {
    localStorage.removeItem(STORAGE_KEY);
  } catch {
    // Nothing was stored.
  }
}

/** One checkout request per cart at a time; an unknown one is repeated with its own key and body. */
export function submitCheckout(args: {
  cartId: number;
  input: CheckoutInput;
  idempotencyKey: string;
  storeName: string;
}): Promise<CheckoutResult> {
  const current = running.get(args.cartId);
  if (current) return current;
  const promise = send(args).finally(() => {
    if (running.get(args.cartId) === promise) running.delete(args.cartId);
  });
  running.set(args.cartId, promise);
  return promise;
}

async function send({
  cartId,
  input,
  idempotencyKey,
  storeName,
}: Parameters<typeof submitCheckout>[0]): Promise<CheckoutResult> {
  const account = owner;
  const earlier = state.unknown[cartId];
  const now = Date.now();
  const attempt: CheckoutAttempt = earlier
    ? { ...earlier, sentAt: now }
    : { cartId, key: idempotencyKey, input, storeName, sentAt: now, firstSentAt: now };
  store(cartId, attempt); // before sending: closing the tab must not lose it
  try {
    const result = await http.post<CheckoutResult>(`carts/${cartId}/checkout`, attempt.input, {
      idempotencyKey: attempt.key,
    });
    if (owner === account) forget(cartId);
    return result;
  } catch (e) {
    if (owner === account) {
      if (isResultUnknown(e) || (earlier && notProcessed(e))) keep(attempt);
      else forget(cartId);
    }
    throw e;
  }
}

/**
 * Settles what is unknown: a cart that is still open a while later was not ordered; one that is
 * gone is asked for again with the same key. Runs when the page opens, on focus and on reconnect.
 */
export function recoverAttempts(readCarts: () => Promise<Cart[]>, onFound: () => void): Promise<void> {
  if (!Object.keys(state.unknown).length && !untold.length) return Promise.resolve();
  recovering ??= recover(readCarts, onFound).finally(() => {
    recovering = null;
  });
  return recovering;
}

async function recover(readCarts: () => Promise<Cart[]>, onFound: () => void) {
  const account = owner;
  const now = Date.now();
  for (const a of Object.values(state.unknown)) {
    if (now - a.firstSentAt >= LONGEST_KEPT && !running.has(a.cartId)) {
      untold.push(a);
      forget(a.cartId);
    }
  }
  let open: Set<number>;
  try {
    open = new Set((await readCarts()).map((c) => c.id));
  } catch {
    return; // no answer: later
  }
  if (owner !== account) return;
  await reportExpired(open);
  for (const a of Object.values(state.unknown)) {
    if (owner !== account) return;
    if (running.has(a.cartId)) continue;
    if (open.has(a.cartId)) {
      if (now - a.sentAt >= SETTLED_AFTER) forget(a.cartId);
      continue;
    }
    try {
      const { order } = await submitCheckout({
        cartId: a.cartId,
        input: a.input,
        idempotencyKey: a.key,
        storeName: a.storeName,
      });
      if (owner !== account) return;
      set({ found: [...state.found, { cartId: a.cartId, order }] });
      onFound();
    } catch {
      // Still unknown (kept) or refused (forgotten).
    }
  }
}

/** Too old to repeat safely: the customer is only told, with the order that fits when there is one. */
async function reportExpired(open: Set<number>) {
  const missing = untold.filter((a) => !open.has(a.cartId));
  untold = [];
  if (!missing.length) return;
  let orders: Order[] = [];
  try {
    orders = (await http.get<{ orders?: Order[] }>('orders')).orders ?? [];
  } catch {
    // The notice is still worth showing without a suggestion.
  }
  set({
    expired: [
      ...state.expired,
      ...missing.map((a) => ({
        cartId: a.cartId,
        storeName: a.storeName,
        at: a.firstSentAt,
        maybe: candidate(a, orders),
      })),
    ],
  });
}

function candidate(a: CheckoutAttempt, orders: Order[]): Order | null {
  const total = a.input.expected_total;
  if (!total) return null;
  const fits = orders.filter((o) => {
    const at = Date.parse(o.created_at);
    return (
      at > a.firstSentAt - CLOCK_ERROR &&
      at < a.sentAt + CLOCK_ERROR &&
      new Big(o.total).eq(total) &&
      (!a.storeName || o.branch.store.name === a.storeName)
    );
  });
  return fits.length === 1 ? (fits[0] ?? null) : null;
}

export const foundSeen = (cartId: number) => set({ found: state.found.filter((f) => f.cartId !== cartId) });
export const expiredSeen = (cartId: number) => set({ expired: state.expired.filter((e) => e.cartId !== cartId) });

const subscribe = (listener: () => void) => {
  listeners.add(listener);
  return () => void listeners.delete(listener);
};
export const useCheckoutAttempts = () => useSyncExternalStore(subscribe, () => state);
