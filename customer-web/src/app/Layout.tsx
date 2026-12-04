import { NavLink, Outlet, Link } from 'react-router';
import { useTranslation } from 'react-i18next';
import mark from '@resources/assets/brand/waffrli_mark.png';
import { useAuth } from '@/shared/auth/AuthProvider';
import { currentLanguage, setLanguage } from '@/shared/i18n';
import { useTheme } from '@/shared/theme/ThemeProvider';
import { ErrorBoundary } from '@/shared/ui/ErrorBoundary';
import { ErrorState } from '@/shared/ui/states';

const NAV = [
  { to: '/', key: 'navHome', end: true },
  { to: '/categories', key: 'navCategories' },
  { to: '/cart', key: 'navCart' },
  { to: '/orders', key: 'navOrders' },
  { to: '/account', key: 'navAccount' },
] as const;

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

export function Layout() {
  const { t } = useTranslation();
  const { status, logout } = useAuth();

  return (
    <div className="flex min-h-dvh flex-col">
      <a
        href="#main"
        className="sr-only z-50 rounded-button bg-surface px-4 py-2 text-ink focus:not-sr-only focus:fixed focus:start-4 focus:top-4"
      >
        {t('skipToContent')}
      </a>
      <header className="bg-hero text-on-hero">
        <div className="mx-auto flex max-w-6xl items-center gap-2 px-4 py-3">
          <Link to="/" className="flex items-center gap-2 rounded-chip font-bold">
            <img src={mark} alt="" width={36} height={36} className="size-9" />
            <span className="text-lg">{t('appTitle')}</span>
          </Link>
          <nav aria-label={t('mainNavigation')} className="ms-6 hidden min-w-0 lg:block">
            <ul className="flex gap-1">
              {NAV.map((item) => (
                <li key={item.to}>
                  <NavLink
                    to={item.to}
                    end={'end' in item}
                    className={({ isActive }) => `btn-ghost ${isActive ? 'text-gold' : 'text-on-hero/85'}`}
                  >
                    {t(item.key)}
                  </NavLink>
                </li>
              ))}
            </ul>
          </nav>
          <div className="ms-auto flex items-center gap-0.5">
            <LanguageToggle />
            <ThemeToggle />
            {status === 'authenticated' ? (
              <button type="button" className="btn-ghost" onClick={() => void logout()}>
                {t('logout')}
              </button>
            ) : (
              <Link to="/login" className="btn-ghost bg-gold text-on-gold hover:bg-gold">
                {t('signIn')}
              </Link>
            )}
          </div>
        </div>
      </header>

      <main id="main" tabIndex={-1} className="mx-auto w-full max-w-6xl flex-1 px-4 pb-10 pt-6">
        <ErrorBoundary fallback={(reset) => <ErrorState message={t('errorGeneric')} onRetry={reset} />}>
          <Outlet />
        </ErrorBoundary>
      </main>

      <footer className="border-t border-line bg-surface px-4 pt-6 pb-24 text-center text-sm text-muted lg:pb-6">
        <nav className="mb-2 flex justify-center gap-4">
          <Link to="/terms" className="underline-offset-4 hover:underline">
            {t('contentTermsTitle')}
          </Link>
          <Link to="/faq" className="underline-offset-4 hover:underline">
            {t('contentFaqTitle')}
          </Link>
        </nav>
        {t('footerRights', { year: new Date().getFullYear() })}
      </footer>

      {/* Bottom navigation below 1024 px (phones and tablets), as in the app. */}
      <nav
        aria-label={t('mainNavigation')}
        className="fixed inset-x-0 bottom-0 z-40 border-t border-nav-line bg-surface lg:hidden"
      >
        <ul className="grid grid-cols-5">
          {NAV.map((item) => (
            <li key={item.to}>
              <NavLink
                to={item.to}
                end={'end' in item}
                className={({ isActive }) =>
                  `flex min-h-14 items-center justify-center px-1 text-center text-xs font-semibold ${isActive ? 'text-nav-active' : 'text-nav-inactive'}`
                }
              >
                {t(item.key)}
              </NavLink>
            </li>
          ))}
        </ul>
      </nav>
    </div>
  );
}
