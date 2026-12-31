/**
 * MSW handlers built from JSON captured from a LOCAL throwaway Laravel
 * (main 82b1bb9, demo seeder). They prove the UI handles the real shapes;
 * they prove nothing about the deployed server.
 */
import { http, type HttpHandler } from 'msw';
import addresses from './fixtures/addresses.json';
import branch from './fixtures/branch.json';
import branchProducts from './fixtures/branch-products.json';
import branches from './fixtures/branches.json';
import cartAdd from './fixtures/cart-add.json';
import checkout from './fixtures/checkout.json';
import cities from './fixtures/cities.json';
import context from './fixtures/context.json';
import currencies from './fixtures/currencies.json';
import favorites from './fixtures/favorites.json';
import me from './fixtures/me.json';
import notifications from './fixtures/notifications.json';
import offers from './fixtures/offers.json';
import order1 from './fixtures/order-1.json';
import order25 from './fixtures/order-25.json';
import order32 from './fixtures/order-32.json';
import orders from './fixtures/orders.json';
import packages from './fixtures/packages.json';
import payments from './fixtures/payments.json';
import plusEligible from './fixtures/plus-eligible.json';
import plusMembership from './fixtures/plus-membership.json';
import plusPlans from './fixtures/plus-plans.json';
import plusRequests from './fixtures/plus-requests.json';
import product from './fixtures/product.json';
import productCategories from './fixtures/product-categories.json';
import refunds from './fixtures/refunds.json';
import search from './fixtures/search.json';
import sliders from './fixtures/sliders.json';
import storeCategories from './fixtures/store-categories.json';
import unread from './fixtures/unread.json';
import wallet from './fixtures/wallet.json';
import walletTx from './fixtures/wallet-tx.json';
import { fail, ok } from './server';

export const fixtures = {
  addresses,
  branch,
  branchProducts,
  branches,
  cartAdd,
  checkout,
  cities,
  context,
  currencies,
  favorites,
  me,
  notifications,
  offers,
  order1,
  order25,
  order32,
  orders,
  packages,
  payments,
  plusEligible,
  plusMembership,
  plusPlans,
  plusRequests,
  product,
  productCategories,
  refunds,
  search,
  sliders,
  storeCategories,
  unread,
  wallet,
  walletTx,
};

const api = (path: string) => `*/api/v1/customer/${path}`;
const ordersById: Record<string, unknown> = { '1': order1, '25': order25, '32': order32 };

/** Read-only customer API for a signed-in demo customer. */
export const customerHandlers: HttpHandler[] = [
  http.get(api('me'), () => ok(me)),
  http.get(api('context'), () => ok(context)),
  http.get(api('addresses'), () => ok(addresses)),
  http.get(api('cities'), () => ok(cities)),
  http.get(api('sliders'), () => ok(sliders)),
  http.get(api('store-categories'), () => ok(storeCategories)),
  http.get(api('product-categories'), () => ok(productCategories)),
  http.get(api('branches'), () => ok(branches)),
  http.get(api('branches/:id'), () => ok(branch)),
  http.get(api('branches/:id/products'), () => ok(branchProducts)),
  http.get(api('branches/:id/products/:pid'), () => ok(product)),
  // Synthetic (2027-01-01 packages), in the shape of CustomerPackageService.
  http.get(api('packages'), () => ok(packages)),
  http.get(api('branches/:id/packages'), () => ok(packages)),
  http.get(api('branches/:id/packages/:pid'), () => ok({ package: packages.packages[0] })),
  http.get(api('search'), () => ok(search)),
  http.get(api('offers'), () => ok(offers)),
  http.get(api('favorites'), () => ok(favorites)),
  http.get(api('carts'), () => ok({ carts: [cartAdd.cart] })),
  http.get(api('carts/:id'), () => ok({ cart: cartAdd.cart })),
  http.get(api('orders'), () => ok(orders)),
  http.get(api('orders/:id'), ({ params }) => {
    const found = ordersById[String(params.id)];
    return found ? ok(found) : fail(404, 'Order not found.');
  }),
  http.get(api('wallet'), () => ok(wallet)),
  http.get(api('wallet/transactions'), () => ok(walletTx)),
  http.get(api('payments'), () => ok(payments)),
  http.get(api('refunds'), () => ok(refunds)),
  http.get(api('currencies'), () => ok(currencies)),
  http.get(api('plus/plans'), () => ok(plusPlans)),
  http.get(api('plus/membership'), () => ok(plusMembership)),
  http.get(api('plus/eligible-discounts'), () => ok(plusEligible)),
  http.get(api('plus/requests'), () => ok(plusRequests)),
  http.get(api('notifications'), () => ok(notifications)),
  http.get(api('notifications/unread-count'), () => ok(unread)),
  http.get(api('content/faqs'), () => ok({ faqs: [] })),
  http.get(api('content/media-credits'), () => ok({ credits: [] })),
  http.get(api('content/terms'), () => fail(404, 'Not found')),
];
