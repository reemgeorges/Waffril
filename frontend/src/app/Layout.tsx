import { useEffect } from 'react';
import { NavLink, Outlet, Link, useLocation } from 'react-router';
import { useTranslation } from 'react-i18next';
import mark from '@resources/assets/brand/waffrli_mark.png';
import navAccount from '@resources/assets/icons/nav_account.svg';
import navCart from '@resources/assets/icons/nav_cart.svg';
import navCategories from '@resources/assets/icons/nav_categories.svg';
import navHome from '@resources/assets/icons/nav_home.svg';
import navOrders from '@resources/assets/icons/nav_orders.svg';
import { useCarts } from '@/features/cart/api';
import { CheckoutRecovery } from '@/features/cart/CheckoutRecovery';
import { useUnreadCount } from '@/features/notifications/api';
import { useAuth } from '@/shared/auth/AuthProvider';
import { currentLanguage, setLanguage } from '@/shared/i18n';
import { useRealtime } from '@/shared/realtime/RealtimeProvider';
import { useTheme } from '@/shared/theme/ThemeProvider';
import { ErrorBoundary } from '@/shared/ui/ErrorBoundary';
import { Icon, type IconName } from '@/shared/ui/Icon';
import { ErrorState } from '@/shared/ui/states';
import { useToast } from '@/shared/ui/Toast';

const NAV: { to: string; key: string; icon: IconName; asset: string; end?: boolean }[] = [
  { to: '/', key: 'navHome', icon: 'home', asset: navHome, end: true },
  { to: '/categories', key: 'navCategories', icon: 'grid', asset: navCategories },
  { to: '/cart', key: 'navCart', icon: 'cart', asset: navCart },
  { to: '/orders', key: 'navOrders', icon: 'receipt', asset: navOrders },
  { to: '/account', key: 'navAccount', icon: 'user', asset: navAccount },
];

/** The app's own navigation icon (assets/icons/nav_*.svg), tinted with the current colour. */
function NavIcon({ asset, className = 'size-[22px]' }: { asset: string; className?: string }) {
  return (
    <span
      aria-hidden="true"
      className={`block bg-current ${className}`}
      style={{
        mask: `url("${asset}") center / contain no-repeat`,
        WebkitMask: `url("${asset}") center / contain no-repeat`,
      }}
    />
  );
}

function LanguageToggle() {
  const { t } = useTranslation();
  const next = currentLanguage() === 'ar' ? 'en' : 'ar';
  // Visible text = accessible name (WCAG 2.5.3); the language's own name, in its own language.
  const label = next === 'ar' ? t('languageArabic') : t('languageEnglish');
  return (
    <button
      type="button"
      className="btn-ghost"
      lang={next}
      title={t('toggleLanguage', { language: label })}
      onClick={() => void setLanguage(next)}
    >
      {label}
    </button>
  );
}

function ThemeToggle() {
  const { t } = useTranslation();
  const { theme, setPreference } = useTheme();
  const next = theme === 'dark' ? 'light' : 'dark';
  return (
    <button
      type="button"
      className="btn-ghost"
      aria-label={t('toggleTheme', { mode: next === 'dark' ? t('themeDark') : t('themeLight') })}
      aria-pressed={theme === 'dark'}
      onClick={() => setPreference(next)}
    >
      <svg aria-hidden="true" viewBox="0 0 24 24" className="size-5" fill="none" stroke="currentColor" strokeWidth="2">
        {theme === 'dark' ? (
          <path d="M12 3v2m0 14v2M5.6 5.6l1.4 1.4m10 10 1.4 1.4M3 12h2m14 0h2M5.6 18.4 7 17m10-10 1.4-1.4M16 12a4 4 0 1 1-8 0 4 4 0 0 1 8 0Z" />
        ) : (
          <path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8Z" />
        )}
      </svg>
    </button>
  );
}

function Badge({ count, label }: { count: number; label?: string }) {
  if (!count) return null;
  return (
    <span
      className="absolute -top-0.5 -end-0.5 flex min-w-5 items-center justify-center rounded-full bg-gold px-1 text-[11px] leading-5 font-bold text-on-gold"
      aria-hidden={label ? undefined : true}
    >
      {count > 99 ? '99+' : count}
    </span>
  );
}

/** In-page toasts for new notifications (the web has no push; F45). */
function NotificationToasts() {
  const { onNotification } = useRealtime();
  const toast = useToast();
  useEffect(() => onNotification((n) => toast.show(n.message ?? n.title ?? '', 'info')), [onNotification, toast]);
  return null;
}

export function Layout() {
  const { t } = useTranslation();
  const { status } = useAuth();
  const signedIn = status === 'authenticated';
  const carts = useCarts();
  const unread = useUnreadCount();
  const location = useLocation();
  // Badge = number of stores (two branches of one store are one group), like the app.
  const cartCount = signedIn ? new Set((carts.data ?? []).map((c) => c.branch.store.id)).size : 0;
  const unreadCount = signedIn ? (unread.data ?? 0) : 0;

  // Move focus to the page on navigation so screen readers announce the new page.
  useEffect(() => {
    document.getElementById('main')?.focus({ preventScroll: true });
    window.scrollTo({ top: 0 });
  }, [location.pathname]);

  return (
    <div className="flex min-h-dvh flex-col">
      <a
        href="#main"
        className="sr-only z-50 rounded-button bg-surface px-4 py-2 text-ink focus:not-sr-only focus:fixed focus:start-4 focus:top-4"
      >
        {t('skipToContent')}
      </a>
      {signedIn ? <NotificationToasts /> : null}
      {signedIn ? <CheckoutRecovery /> : null}
      <header className={`bg-hero text-on-hero ${signedIn ? 'hidden lg:block' : ''}`}>
        <div className="mx-auto flex max-w-6xl items-center gap-1 px-4 py-3">
          <Link to="/" className="flex min-w-0 items-center gap-2 rounded-chip font-bold">
            <img src={mark} alt="" width={36} height={36} className="size-9" />
            <span className="truncate text-lg">{t('appTitle')}</span>
          </Link>
          <nav aria-label={t('mainNavigation')} className="ms-6 hidden min-w-0 lg:block">
            <ul className="flex gap-1">
              {NAV.map((item) => (
                <li key={item.to}>
                  <NavLink
                    to={item.to}
                    end={item.end ?? false}
                    className={({ isActive }) => `btn-ghost relative ${isActive ? 'text-gold' : 'text-on-hero/85'}`}
                  >
                    {t(item.key)}
                    {item.to === '/cart' ? <Badge count={cartCount} /> : null}
                  </NavLink>
                </li>
              ))}
            </ul>
          </nav>
          <div className="ms-auto flex items-center gap-0.5">
            {signedIn ? (
              <>
                <Link to="/search" className="btn-ghost" aria-label={t('searchTitle')}>
                  <Icon name="search" />
                </Link>
                <Link to="/favorites" className="btn-ghost hidden sm:inline-flex" aria-label={t('favoritesTitle')}>
                  <Icon name="heart" />
                </Link>
                <Link to="/notifications" className="btn-ghost relative">
                  <Icon name="bell" />
                  {/* sr-only text instead of aria-label: the visible badge digit need not appear in the name. */}
                  <span className="sr-only">
                    {unreadCount ? t('notificationsUnreadCount', { count: unreadCount }) : t('notifications')}
                  </span>
                  <Badge count={unreadCount} />
                </Link>
              </>
            ) : null}
            <LanguageToggle />
            <ThemeToggle />
            {!signedIn && status !== 'loading' ? (
              <Link to="/login" className="btn-ghost bg-gold text-on-gold hover:bg-gold">
                {t('signIn')}
              </Link>
            ) : null}
          </div>
        </div>
      </header>

      <main
        id="main"
        tabIndex={-1}
        className={`mx-auto w-full max-w-6xl flex-1 px-4 pt-6 outline-none ${signedIn ? 'pb-28 lg:pb-10' : 'pb-10'}`}
      >
        <ErrorBoundary fallback={(reset) => <ErrorState message={t('errorGeneric')} onRetry={reset} />}>
          <Outlet />
        </ErrorBoundary>
      </main>

      <footer
        className={`border-t border-line bg-surface px-4 pt-6 pb-6 text-center text-sm text-muted ${signedIn ? 'hidden lg:block' : ''}`}
      >
        <nav aria-label={t('footerNavigation')} className="mb-2 flex flex-wrap justify-center gap-x-4 gap-y-2">
          <Link to="/terms" className="underline-offset-4 hover:underline">
            {t('contentTermsTitle')}
          </Link>
          <Link to="/faq" className="underline-offset-4 hover:underline">
            {t('contentFaqTitle')}
          </Link>
          <Link to="/contact" className="underline-offset-4 hover:underline">
            {t('contactInfoTitle')}
          </Link>
          <Link to="/credits" className="underline-offset-4 hover:underline">
            {t('creditsTitle')}
          </Link>
          <Link to="/privacy-policy" className="underline-offset-4 hover:underline">
            {t('privacyTitle')}
          </Link>
          <Link to="/delete-account" className="underline-offset-4 hover:underline">
            {t('deleteAccountTitle')}
          </Link>
        </nav>
        {t('footerRights', { year: new Date().getFullYear() })}
      </footer>

      {signedIn ? <BottomNav cartCount={cartCount} /> : null}
    </div>
  );
}

/**
 * Bottom navigation below 1024 px, as in the app (app_bottom_nav.dart): a full-width bar that rises
 * into a soft hump around the cart, drawn as a green circle; the selected tab sits on a soft pill.
 */
function BottomNav({ cartCount }: { cartCount: number }) {
  const { t } = useTranslation();
  return (
    <nav aria-label={t('mainNavigation')} className="fixed inset-x-0 bottom-0 z-40 lg:hidden">
      <span
        aria-hidden="true"
        className="pointer-events-none absolute start-1/2 top-0 size-[68px] -translate-x-1/2 -translate-y-5 rounded-full border-t border-nav-line bg-surface shadow-[0_-4px_10px_-6px_rgba(11,42,28,0.18)] rtl:translate-x-1/2"
      />
      <div className="relative border-t border-nav-line bg-surface pb-[env(safe-area-inset-bottom)] shadow-[0_-2px_8px_rgba(11,42,28,0.08)] dark:shadow-none">
        <ul className="relative grid grid-cols-5">
          {NAV.map((item) =>
            item.to === '/cart' ? (
              <li key={item.to} className="flex justify-center">
                <NavLink to={item.to} className="group relative flex min-h-16 flex-col items-center justify-end pb-1.5">
                  {({ isActive }) => (
                    <>
                      <span
                        className={`absolute -top-6 flex size-[54px] items-center justify-center rounded-full bg-primary text-on-primary shadow-[0_6px_14px_-4px_rgba(7,92,61,0.55)] transition-transform duration-200 group-active:scale-95 ${isActive ? 'ring-2 ring-gold ring-offset-2 ring-offset-surface' : ''}`}
                      >
                        <NavIcon asset={item.asset} className="size-6" />
                        {cartCount ? (
                          <span className="absolute -top-0.5 -end-0.5 flex min-w-5 items-center justify-center rounded-full bg-gold px-1 text-[11px] leading-5 font-bold text-on-gold ring-2 ring-surface">
                            {cartCount > 99 ? '99+' : cartCount}
                          </span>
                        ) : null}
                      </span>
                      <span
                        className={`max-w-full truncate text-[11px] font-semibold ${isActive ? 'text-nav-active' : 'text-nav-inactive'}`}
                      >
                        {t(item.key)}
                      </span>
                    </>
                  )}
                </NavLink>
              </li>
            ) : (
              <li key={item.to}>
                <NavLink
                  to={item.to}
                  end={item.end ?? false}
                  className={({ isActive }) =>
                    `group flex min-h-16 flex-col items-center justify-center gap-0.5 px-1 text-center text-[11px] font-semibold ${isActive ? 'text-nav-active' : 'text-nav-inactive'}`
                  }
                >
                  {({ isActive }) => (
                    <>
                      <span
                        className={`flex h-[30px] items-center justify-center rounded-full transition-all duration-[240ms] ease-[cubic-bezier(0.33,1,0.68,1)] ${isActive ? 'w-[52px] bg-chip' : 'w-[30px] bg-transparent'}`}
                      >
                        <span
                          className={`transition-transform duration-[260ms] ease-[cubic-bezier(0.34,1.56,0.64,1)] ${isActive ? '-translate-y-px scale-[1.08]' : ''}`}
                        >
                          <NavIcon asset={item.asset} />
                        </span>
                      </span>
                      <span className="max-w-full truncate">{t(item.key)}</span>
                    </>
                  )}
                </NavLink>
              </li>
            ),
          )}
        </ul>
      </div>
    </nav>
  );
}
