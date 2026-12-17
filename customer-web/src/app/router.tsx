import type { RouteObject } from 'react-router';
import { FaqPage, TermsPage } from '@/features/content/ContentPages';
import { LandingPage } from '@/pages/LandingPage';
import { LoginPage } from '@/pages/LoginPage';
import { NotFoundPage } from '@/pages/NotFoundPage';
import { PlaceholderPage } from '@/pages/PlaceholderPage';
import { RequireAuth } from '@/shared/auth/RequireAuth';
import { Layout } from './Layout';

/**
 * Public: landing, login, terms, FAQ (E60/E61 are public).
 * Everything else needs a session: there is no guest browsing (handoff 11).
 */
export const routes: RouteObject[] = [
  {
    element: <Layout />,
    children: [
      { index: true, element: <LandingPage /> },
      { path: 'login', element: <LoginPage /> },
      { path: 'terms', element: <TermsPage /> },
      { path: 'faq', element: <FaqPage /> },
      ...(
        [
          ['categories', 'navCategories'],
          ['cart', 'navCart'],
          ['orders', 'navOrders'],
          ['account', 'navAccount'],
        ] as const
      ).map(([path, titleKey]) => ({
        path,
        element: (
          <RequireAuth>
            <PlaceholderPage titleKey={titleKey} />
          </RequireAuth>
        ),
      })),
      { path: '*', element: <NotFoundPage /> },
    ],
  },
];
