import { useRef, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { useAuth } from '@/shared/auth/AuthProvider';
import { formatDate } from '@/shared/format/format';
import { currentLanguage, setLanguage, type Language } from '@/shared/i18n';
import { useTheme } from '@/shared/theme/ThemeProvider';
import { ConfirmDialog } from '@/shared/ui/Dialog';
import { Icon, type IconName } from '@/shared/ui/Icon';
import { Img, ListSkeleton, PageHeader, QueryView, useErrorMessage } from '@/shared/ui/kit';
import { Spinner } from '@/shared/ui/states';
import { useToast } from '@/shared/ui/Toast';
import { usePlusMembership } from '../plus/api';
import { useAvatar, useCurrencies, useMe, useUpdateProfile } from './api';

/**
 * F08 account hub, as the app's Account tab (2026-12-06 glass edition): the brand header, an
 * identity card (avatar ring, name, phone, edit pencil; member footer for PLUS), the PLUS and
 * Favorites shortcut cards, two menu groups (the wallet marked "coming soon", as in the app) and a
 * bare red logout action.
 */
export function AccountPage() {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const me = useMe();
  const membership = usePlusMembership();
  const { logout } = useAuth();
  const [confirm, setConfirm] = useState(false);
  const member = membership.data?.status === 'active' ? membership.data : null;
  const until = member?.current_cycle?.ends_at ?? null;
  const name = [me.data?.first_name, me.data?.last_name].filter(Boolean).join(' ');
  const groups: { to?: string; icon: IconName; tint: string; label: string; soon?: string }[][] = [
    [
      { to: '/account/addresses', icon: 'pin', tint: '#5f5489', label: t('accountAddresses') },
      { icon: 'wallet', tint: '#2e6b4e', label: t('accountWallet'), soon: t('accountWalletSoon') },
      { to: '/account/settings', icon: 'settings', tint: '#5a6b7a', label: t('settingsTitle') },
    ],
    [
      { to: '/faq', icon: 'help', tint: '#3f6e8c', label: t('contentFaqTitle') },
      { to: '/terms', icon: 'doc', tint: '#8a4553', label: t('contentTermsTitle') },
      { to: '/contact', icon: 'chat', tint: '#2e6b4e', label: t('contactInfoTitle') },
    ],
  ];
  return (
    <div className="mx-auto max-w-3xl">
      <PageHeader
        title={t('navAccount')}
        eyebrow={member ? t('accountPlusMember') : undefined}
        subtitle={t('accountSubtitle')}
      />
      <section
        className={`-mt-12 mb-4 rounded-[20px] p-4 shadow-[0_8px_22px_-10px_rgba(5,61,46,0.35)] ${member ? 'border border-[#e3cb8e]/80 bg-gradient-to-br from-[#0f4a39] to-[#083528] text-white' : 'card relative'}`}
      >
        <div className="flex items-center gap-3">
          <span
            className={`rounded-full p-[3px] ${member ? 'bg-[conic-gradient(#e3cb8e,transparent_60%,#e3cb8e)]' : 'bg-[conic-gradient(var(--wf-accent),transparent_60%,var(--wf-accent))]'}`}
          >
            <Avatar src={me.data?.avatar_url} name={name} className="size-16 border-2 border-surface text-xl" />
          </span>
          <div className="min-w-0 flex-1">
            <h2 className="truncate text-lg font-bold">{name || t('accountGreeting', { name: '' })}</h2>
            {me.data ? (
              <p dir="ltr" className={`truncate text-sm ${member ? 'text-white/80' : 'text-muted'} rtl:text-right`}>
                {me.data.phone}
              </p>
            ) : null}
          </div>
          <Link
            to="/account/profile"
            aria-label={t('accountEditProfile')}
            className={`flex size-10 items-center justify-center rounded-full border ${member ? 'border-white/25 bg-white/10' : 'border-line bg-surface'} `}
          >
            <Icon name="edit" className="size-5" />
          </Link>
        </div>
        {member ? (
          <div className="mt-3 flex items-center gap-3 border-t border-[#e3cb8e]/30 pt-3">
            <span
              className="inline-flex items-center gap-1 rounded-full bg-gold px-2 py-0.5 text-[11px] font-extrabold tracking-wider text-on-gold"
              dir="ltr"
            >
              <Icon name="crown" className="size-3" />
              PLUS
            </span>
            {until ? (
              <span className="flex-1 truncate text-end text-xs font-semibold text-gold">
                {t('plusValidUntil')} {formatDate(until, lang)}
              </span>
            ) : null}
          </div>
        ) : null}
      </section>

      {/* Two tiles side by side, as in the app; one under the other only on very narrow screens. */}
      <div className="mb-4 grid gap-3 min-[340px]:grid-cols-2">
        <Link
          to="/plus"
          className="relative flex min-h-[72px] items-center gap-2.5 overflow-hidden rounded-[20px] border border-[#e3cb8e]/80 bg-gradient-to-br from-[#0f4a39] to-[#083528] p-3 text-white shadow-[0_10px_16px_-4px_rgba(201,163,90,0.14)]"
        >
          <span className="stub-sweep flex size-10 shrink-0 items-center justify-center rounded-[12px] bg-gradient-to-br from-[#efd9a0] to-[#c9a35a] text-[#1f1405]">
            <Icon name="crown" />
          </span>
          <span className="min-w-0 flex-1">
            <span className="block truncate font-bold text-[#e6cf94]">{t('accountPlusShort')}</span>
            <span className="block text-[11px] leading-tight text-white/75">{t('accountPlusSubtitle')}</span>
          </span>
          <span className="flex size-6 shrink-0 items-center justify-center rounded-full border border-[#e3cb8e]/70 text-[#e3cb8e]">
            <Icon name="chevron" className="size-4" />
          </span>
        </Link>
        <Link to="/favorites" className="card flex min-h-[72px] items-center gap-2.5 rounded-[20px] p-3">
          <span className="flex size-10 shrink-0 items-center justify-center rounded-[12px] bg-[#b4233c]/10 text-[#a3324a]">
            <Icon name="heart" className="size-[26px]" />
          </span>
          <span className="min-w-0 flex-1 truncate text-[15px] font-bold">{t('accountFavorites')}</span>
          <Icon name="chevron" className="size-4 shrink-0 text-muted" />
        </Link>
      </div>

      {groups.map((group, gi) => (
        <nav
          key={gi}
          aria-label={gi === 0 ? t('navAccount') : t('contentFaqTitle')}
          className="card mb-4 overflow-hidden rounded-[20px]"
        >
          <ul className="divide-y divide-line">
            {group.map((item) => {
              const row = (
                <>
                  <span className="flex w-9 justify-center dark:brightness-150" style={{ color: item.tint }}>
                    <Icon name={item.icon} className="size-6" />
                  </span>
                  <span className="flex-1 font-semibold">{item.label}</span>
                  {item.soon ? (
                    <span className="rounded-full bg-[#e3eefa] px-2 py-0.5 text-[11px] font-semibold text-[#2f5f8a] dark:bg-[#2b3a48] dark:text-[#a9c8e6]">
                      {item.soon}
                    </span>
                  ) : null}
                  <Icon name="chevron" className="size-4 text-muted" />
                </>
              );
              return (
                <li key={item.label}>
                  {item.to ? (
                    <Link to={item.to} className="flex min-h-14 items-center gap-3 px-4 py-2.5 hover:bg-chip">
                      {row}
                    </Link>
                  ) : (
                    <div aria-disabled="true" className="flex min-h-14 items-center gap-3 px-4 py-2.5 opacity-90">
                      {row}
                    </div>
                  )}
                </li>
              );
            })}
          </ul>
        </nav>
      ))}

      <div className="flex justify-center">
        <button
          type="button"
          className="btn-ghost min-h-12 px-5 text-[#c2413b] hover:bg-[#c2413b]/10"
          onClick={() => setConfirm(true)}
        >
          <Icon name="logout" className="size-5" />
          {t('logout')}
        </button>
      </div>
      <ConfirmDialog
        open={confirm}
        onOpenChange={setConfirm}
        title={t('logoutConfirmTitle')}
        body={t('logoutConfirmBody')}
        confirmLabel={t('logout')}
        danger
        onConfirm={() => void logout()}
      />
    </div>
  );
}

/** The photo, or the first letters of the two names on a soft disc, as in the app. */
function Avatar({ src, name, className }: { src?: string | null | undefined; name: string; className: string }) {
  const initials = name
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((part) => [...part][0]?.toUpperCase())
    // Kept apart in Arabic, so the two letters do not join into one shape.
    .join('\u200c');
  if (src || !initials) return <Img src={src} alt="" icon="user" className={`rounded-full bg-surface ${className}`} />;
  return (
    // Drawn by CSS: decoration, not part of the name of the button around it.
    <span
      aria-hidden="true"
      data-initials={initials}
      className={`flex items-center justify-center rounded-full bg-surface font-bold text-accent before:content-[attr(data-initials)] ${className}`}
    />
  );
}

const AVATAR_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
const AVATAR_MAX = 3072 * 1024;

/**
 * As the app's "account information": who the account belongs to as read-only identity rows (first
 * name, last name, phone). Nothing here is editable; the profile photo keeps its own change / remove.
 */
export function ProfilePage() {
  const { t } = useTranslation();
  const me = useMe();
  return (
    <div className="mx-auto max-w-2xl">
      <PageHeader title={t('accountInfoTitle')} back="/account" />
      <div className="relative -mt-10">
        <QueryView query={me} loading={<ListSkeleton rows={3} />}>
          {(user) => <ProfileInfo key={user.id} user={user} />}
        </QueryView>
      </div>
    </div>
  );
}

function ProfileInfo({ user }: { user: NonNullable<ReturnType<typeof useMe>['data']> }) {
  const { t } = useTranslation();
  const toast = useToast();
  const errorMessage = useErrorMessage();
  const { upload, remove } = useAvatar();
  const fileRef = useRef<HTMLInputElement>(null);
  const [menu, setMenu] = useState(false);
  const busy = upload.isPending || remove.isPending;

  function onFile(file: File | undefined) {
    if (!file) return;
    if (!AVATAR_TYPES.includes(file.type) || file.size > AVATAR_MAX) {
      toast.show(`${t('avatarChoose')}: JPG, PNG, WebP ≤ 3 MB`, 'error');
      return;
    }
    upload.mutate(file, {
      onSuccess: () => toast.show(t('avatarUpdated')),
      onError: (err) => toast.show(errorMessage(err), 'error'),
    });
  }

  const rows: { icon: IconName; label: string; value: string | null; ltr?: boolean }[] = [
    { icon: 'user', label: t('accountInfoFirstName'), value: user.first_name ?? null },
    { icon: 'doc', label: t('accountInfoLastName'), value: user.last_name ?? null },
    { icon: 'phone', label: t('accountInfoPhone'), value: user.phone, ltr: true },
  ];
  return (
    <div className="flex flex-col items-center gap-5">
      <input
        ref={fileRef}
        type="file"
        accept={AVATAR_TYPES.join(',')}
        className="sr-only"
        tabIndex={-1}
        aria-hidden="true"
        onChange={(e) => onFile(e.target.files?.[0])}
      />
      <div className="relative">
        <button
          type="button"
          aria-label={t('avatarChoose')}
          aria-expanded={menu}
          disabled={busy}
          onClick={() => setMenu((m) => !m)}
          className="relative block rounded-full"
        >
          <Avatar
            src={user.avatar_url}
            name={[user.first_name, user.last_name].filter(Boolean).join(' ')}
            className="size-28 border-2 border-chip text-4xl"
          />
          {busy ? (
            <span className="absolute inset-0 flex items-center justify-center rounded-full bg-black/30">
              <Spinner className="size-6 text-white" />
            </span>
          ) : null}
          <span className="absolute end-0 bottom-1 flex size-9 items-center justify-center rounded-full border-2 border-surface bg-primary text-on-primary">
            <Icon name="camera" className="size-[18px]" />
          </span>
        </button>
        {menu ? (
          <div className="card absolute top-full start-1/2 z-20 mt-2 flex w-56 -translate-x-1/2 flex-col overflow-hidden rounded-[16px] rtl:translate-x-1/2">
            <button
              type="button"
              className="flex items-center gap-3 px-4 py-3 text-start hover:bg-chip"
              onClick={() => {
                setMenu(false);
                fileRef.current?.click();
              }}
            >
              <Icon name="camera" className="size-5" />
              {t('avatarChoose')}
            </button>
            {user.avatar_url ? (
              <button
                type="button"
                className="flex items-center gap-3 px-4 py-3 text-start text-danger hover:bg-chip"
                onClick={() => {
                  setMenu(false);
                  remove.mutate(undefined, {
                    onSuccess: () => toast.show(t('avatarUpdated')),
                    onError: (err) => toast.show(errorMessage(err), 'error'),
                  });
                }}
              >
                <Icon name="trash" className="size-5" />
                {t('avatarRemove')}
              </button>
            ) : null}
          </div>
        ) : null}
      </div>
      <ul className="card w-full divide-y divide-line overflow-hidden rounded-[20px]">
        {rows.map((r) => (
          <li key={r.label} className="flex items-center gap-3 px-4 py-3">
            <span className="flex size-10 shrink-0 items-center justify-center rounded-[12px] border border-accent/15 bg-accent/10 text-accent">
              <Icon name={r.icon} className="size-5" />
            </span>
            <div className="min-w-0">
              <p className="text-xs text-muted">{r.label}</p>
              <p className="font-semibold" dir={r.ltr ? 'ltr' : undefined}>
                {r.value || '—'}
              </p>
            </div>
          </li>
        ))}
      </ul>
    </div>
  );
}

/** The app's settings section card: a tinted topic tile, a title and a quiet helper, then the choices. */
function SettingsSection({
  icon,
  title,
  helper,
  children,
}: {
  icon: IconName;
  title: string;
  helper: string;
  children: ReactNode;
}) {
  return (
    <fieldset className="card rounded-[20px] p-4">
      <legend className="sr-only">{title}</legend>
      <div className="mb-3 flex items-center gap-3">
        <span className="flex size-10 shrink-0 items-center justify-center rounded-[12px] border border-accent/15 bg-accent/10 text-accent">
          <Icon name={icon} className="size-5" />
        </span>
        <div>
          <p className="font-bold">{title}</p>
          <p className="text-[13px] text-muted">{helper}</p>
        </div>
      </div>
      {children}
    </fieldset>
  );
}

/** Selectable surface with the round selection mark (the app's _ChoiceShell + _SelectMark). */
function Choice({
  name,
  checked,
  onChange,
  children,
  footer,
  lang,
}: {
  name: string;
  checked: boolean;
  onChange: () => void;
  children?: ReactNode;
  /** The row with the name; the selection mark closes it. */
  footer: ReactNode;
  lang?: string;
}) {
  return (
    <label
      lang={lang}
      className={`relative flex cursor-pointer flex-col gap-2 rounded-[16px] border p-2.5 transition-colors has-[:focus-visible]:outline-3 has-[:focus-visible]:outline-gold ${checked ? 'border-accent bg-accent/5' : 'border-line'}`}
    >
      <input type="radio" name={name} className="sr-only" checked={checked} onChange={onChange} />
      {children}
      <span className="flex min-h-8 items-center gap-1.5">
        {footer}
        <span
          aria-hidden="true"
          className={`flex size-5 shrink-0 items-center justify-center rounded-full ${checked ? 'bg-accent text-on-primary' : 'border border-line'}`}
        >
          {checked ? <Icon name="check" className="size-3.5" /> : null}
        </span>
      </span>
    </label>
  );
}

/** The round letter or symbol before a choice's name (green when it is the chosen one). */
function Glyph({ selected, children }: { selected: boolean; children: ReactNode }) {
  return (
    <span
      aria-hidden="true"
      className={`flex size-[34px] shrink-0 items-center justify-center rounded-full text-sm font-bold ${selected ? 'bg-primary text-on-primary' : 'bg-chip text-accent'}`}
    >
      {children}
    </span>
  );
}

/** A miniature of the app in one palette: green header, profile card, two cards and the bar. */
function MiniApp({ dark }: { dark: boolean }) {
  const bg = dark ? '#26292d' : '#f0f3ed';
  const card = dark ? '#353a3f' : '#ffffff';
  const hero = dark ? '#1f3a2f' : '#053d2e';
  return (
    <svg aria-hidden="true" viewBox="0 0 120 80" className="w-full rounded-[10px]">
      <rect width="120" height="80" fill={bg} />
      <path d="M0 0H120V22C86 30 40 18 0 26Z" fill={hero} />
      <rect x="10" y="20" width="100" height="18" rx="5" fill={card} />
      <rect x="10" y="42" width="48" height="14" rx="4" fill={card} />
      <rect x="62" y="42" width="48" height="14" rx="4" fill={card} />
      <rect x="10" y="64" width="100" height="10" rx="5" fill={card} />
      <rect x="20" y="66" width="14" height="6" rx="3" fill={dark ? '#34443c' : '#edf6ee'} />
    </svg>
  );
}

/** F46, as the app's settings: language cards, appearance cards with previews, display currency. */
export function SettingsPage() {
  const { t } = useTranslation();
  const { theme, setPreference } = useTheme();
  const me = useMe();
  const currencies = useCurrencies();
  const update = useUpdateProfile();
  const toast = useToast();
  const errorMessage = useErrorMessage();
  const lang = currentLanguage();

  function changeLanguage(next: Language) {
    void setLanguage(next);
    // Server messages and notifications follow the profile language.
    update.mutate({ language: next }, { onError: (e) => toast.show(errorMessage(e), 'error') });
  }

  const selectedCurrency = me.data?.display_currency?.id ?? currencies.data?.find((c) => c.is_default)?.id;
  function chooseCurrency(id: number) {
    if (id === selectedCurrency || update.isPending) return;
    update.mutate(
      { display_currency_id: id },
      {
        onSuccess: () => toast.show(t('currencySaved')),
        onError: (e) => toast.show(errorMessage(e), 'error'),
      },
    );
  }

  return (
    <div className="mx-auto max-w-2xl">
      <PageHeader title={t('settingsTitle')} eyebrow={t('preferencesTitle')} back="/account" />
      <div className="relative -mt-10 flex flex-col gap-4">
        <SettingsSection icon="globe" title={t('languageLabel')} helper={t('languageHelper')}>
          <div className="grid grid-cols-2 gap-2">
            {(['ar', 'en'] as const).map((l) => (
              <Choice
                key={l}
                name="language"
                lang={l}
                checked={lang === l}
                onChange={() => changeLanguage(l)}
                footer={
                  <>
                    <Glyph selected={lang === l}>
                      {l === 'ar' ? t('languageArabicShort') : t('languageEnglishShort')}
                    </Glyph>
                    <span className="min-w-0 flex-1 truncate text-[15px] font-bold">
                      {l === 'ar' ? t('languageArabic') : t('languageEnglish')}
                    </span>
                  </>
                }
              />
            ))}
          </div>
        </SettingsSection>
        <SettingsSection icon="settings" title={t('themeLabel')} helper={t('themeHelper')}>
          <div className="grid grid-cols-2 gap-2">
            {(['light', 'dark'] as const).map((m) => (
              <Choice
                key={m}
                name="theme"
                checked={theme === m}
                onChange={() => setPreference(m)}
                footer={
                  <>
                    <Icon name={m === 'light' ? 'sun' : 'moon'} className="size-[18px] shrink-0 text-muted" />
                    <span className="min-w-0 flex-1 text-sm font-bold whitespace-nowrap">
                      {m === 'light' ? t('themeLight') : t('themeDark')}
                    </span>
                  </>
                }
              >
                <MiniApp dark={m === 'dark'} />
              </Choice>
            ))}
          </div>
        </SettingsSection>
        {/* As the app: shown once the customer and at least two currencies are known. */}
        {me.data && currencies.data && currencies.data.length > 1 ? (
          <SettingsSection icon="cash" title={t('currencyLabel')} helper={t('currencyHelper')}>
            <div className="flex flex-col gap-2" aria-busy={update.isPending}>
              {currencies.data.map((c) => {
                const selected = c.id === selectedCurrency;
                return (
                  <Choice
                    key={c.id}
                    name="currency"
                    checked={selected}
                    onChange={() => chooseCurrency(c.id)}
                    footer={
                      <>
                        <Glyph selected={selected}>{c.symbol || c.code}</Glyph>
                        <span className="min-w-0 flex-1 text-[15px] font-bold">
                          {c.is_default ? t('currencyDefault', { code: c.code }) : `${c.name} (${c.code})`}
                        </span>
                      </>
                    }
                  />
                );
              })}
            </div>
          </SettingsSection>
        ) : null}
        <SettingsSection icon="shield" title={t('privacySectionTitle')} helper={t('privacySectionHelper')}>
          <ul className="divide-y divide-line">
            {(
              [
                { to: '/privacy-policy', icon: 'doc', label: t('privacyPolicy'), danger: false },
                { to: '/credits', icon: 'camera', label: t('creditsTitle'), danger: false },
                { to: '/delete-account', icon: 'trash', label: t('deleteAccount'), danger: true },
              ] as const
            ).map((row) => (
              <li key={row.to}>
                <Link
                  to={row.to}
                  className={`flex min-h-12 items-center gap-3 rounded-[12px] px-1 font-semibold hover:bg-chip ${row.danger ? 'text-danger' : ''}`}
                >
                  <Icon name={row.icon} className="size-5" />
                  <span className="flex-1">{row.label}</span>
                  <Icon name="chevron" className={`size-4 ${row.danger ? '' : 'text-muted'}`} />
                </Link>
              </li>
            ))}
          </ul>
        </SettingsSection>
      </div>
    </div>
  );
}
