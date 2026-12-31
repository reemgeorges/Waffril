import type { ReactNode } from 'react';
import type { RouteObject } from 'react-router';
import { AccountPage, ProfilePage, SettingsPage } from '@/features/account/AccountPages';
import { ContactPage } from '@/features/content/ContactPage';
import { DeleteAccountPage } from '@/features/account/DeleteAccountPage';
import { AddressesPage } from '@/features/addresses/AddressesPage';
import { LoginPage } from '@/features/auth/LoginPage';
import { CartPage } from '@/features/cart/CartPage';
import { OrderPlacedPage } from '@/features/cart/OrderPlacedPage';
import { CheckoutPage } from '@/features/cart/CheckoutPage';
import {
  CategoriesPage,
  FavoritesPage,
  OffersPage,
  ProductPage,
  SearchPage,
  StoresPage,
} from '@/features/catalog/pages';
import { StorePage } from '@/features/catalog/StorePage';
import { CreditsPage, FaqPage, PrivacyPolicyPage, TermsPage } from '@/features/content/ContentPages';
import { PackagePage, RestaurantOffersPage } from '@/features/catalog/packages';
import { NotificationsPage } from '@/features/notifications/NotificationsPage';
import { RatingPage } from '@/features/orders/RatingPage';
import { TrackingPage } from '@/features/orders/TrackingPage';
import { OrderDetailPage } from '@/features/orders/OrderDetailPage';
import { OrdersPage } from '@/features/orders/OrdersPage';
import {
  PlusBenefitsPage,
  PlusDiscountsPage,
  PlusPage,
  PlusRequestPage,
  PlusRequestsPage,
} from '@/features/plus/PlusPage';
import { WalletPage } from '@/features/wallet/WalletPage';
import { HomeOrLanding } from '@/pages/HomeOrLanding';
import { NotFoundPage } from '@/pages/NotFoundPage';
import { RequireAuth } from '@/shared/auth/RequireAuth';
import { Layout } from './Layout';

const secured = (path: string, element: ReactNode): RouteObject => ({
  path,
  element: <RequireAuth>{element}</RequireAuth>,
});

/**
 * Public: landing, login, terms, FAQ, photo credits (E60/E61 are public), privacy policy and
 * account deletion (2026-12-24; deletion itself requires the phone one-time code).
 * Everything else needs a session: there is no guest browsing (handoff 11).
 */
export const routes: RouteObject[] = [
  {
    element: <Layout />,
    children: [
      { index: true, element: <HomeOrLanding /> },
      { path: 'login', element: <LoginPage /> },
      { path: 'terms', element: <TermsPage /> },
      { path: 'faq', element: <FaqPage /> },
      { path: 'contact', element: <ContactPage /> },
      { path: 'credits', element: <CreditsPage /> },
      // 2026-12-24 (phase 5): public pages required by Google Play.
      { path: 'privacy-policy', element: <PrivacyPolicyPage /> },
      { path: 'delete-account', element: <DeleteAccountPage /> },
      secured('categories', <CategoriesPage />),
      secured('stores', <StoresPage />),
      secured('stores/:branchId', <StorePage />),
      secured('stores/:branchId/products/:productId', <ProductPage />),
      secured('stores/:branchId/packages/:packageId', <PackagePage />),
      secured('restaurant-offers', <RestaurantOffersPage />),
      secured('search', <SearchPage />),
      secured('offers', <OffersPage />),
      secured('favorites', <FavoritesPage />),
      secured('cart', <CartPage />),
      secured('checkout/:cartId', <CheckoutPage />),
      secured('order-placed/:orderId', <OrderPlacedPage />),
      secured('orders', <OrdersPage />),
      secured('orders/:orderId', <OrderDetailPage />),
      secured('orders/:orderId/track', <TrackingPage />),
      secured('orders/:orderId/rate', <RatingPage />),
      secured('account', <AccountPage />),
      secured('account/profile', <ProfilePage />),
      secured('account/addresses', <AddressesPage />),
      secured('account/settings', <SettingsPage />),
      secured('wallet', <WalletPage />),
      secured('plus', <PlusPage />),
      secured('plus/request', <PlusRequestPage />),
      secured('plus/discounts', <PlusDiscountsPage />),
      secured('plus/benefits', <PlusBenefitsPage />),
      secured('plus/requests', <PlusRequestsPage />),
      secured('notifications', <NotificationsPage />),
      { path: '*', element: <NotFoundPage /> },
    ],
  },
];
