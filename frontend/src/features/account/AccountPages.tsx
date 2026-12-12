import { useRef, useState, type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { isApiError } from '@/shared/api/errors';
import { useAuth } from '@/shared/auth/AuthProvider';
import { formatDate, ltr } from '@/shared/format/format';
import { currentLanguage, setLanguage, type Language } from '@/shared/i18n';
import { useTheme } from '@/shared/theme/ThemeProvider';
import { ConfirmDialog } from '@/shared/ui/Dialog';
import { TextField } from '@/shared/ui/Field';
import { Icon, type IconName } from '@/shared/ui/Icon';
import { Chip, Img, ListSkeleton, PageHeader, QueryView, useErrorMessage } from '@/shared/ui/kit';
import { Spinner } from '@/shared/ui/states';
import { useToast } from '@/shared/ui/Toast';
import { usePlusMembership } from '../plus/api';
import { useAvatar, useCurrencies, useEmailVerification, useMe, useUpdateProfile, type ProfilePatch } from './api';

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
      { to: '/terms', icon: 'doc', tint: '#7a6a4f', label: t('contentTermsTitle') },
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
            <Img
              src={me.data?.avatar_url}
              alt=""
              icon="user"
              className="size-16 rounded-full border-2 border-surface"
            />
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

      <div className="mb-4 grid gap-3 sm:grid-cols-2">
        <Link
          to="/plus"
          className="relative flex min-h-20 items-center gap-3 overflow-hidden rounded-[20px] border border-[#e3cb8e]/80 bg-gradient-to-br from-[#0f4a39] to-[#083528] p-4 text-white shadow-[0_10px_16px_-4px_rgba(201,163,90,0.14)]"
        >
          <span className="stub-sweep flex size-11 shrink-0 items-center justify-center rounded-[12px] bg-gradient-to-br from-[#efd9a0] to-[#c9a35a] text-[#1f1405]">
            <Icon name="crown" />
          </span>
          <span className="min-w-0 flex-1">
            <span className="block truncate font-bold text-[#e6cf94]">{t('accountPlusShort')}</span>
            <span className="block truncate text-xs text-white/75">{t('accountPlusSubtitle')}</span>
          </span>
          <span className="flex size-7 items-center justify-center rounded-full border border-[#e3cb8e]/70 text-[#e3cb8e]">
            <Icon name="chevron" className="size-4" />
          </span>
        </Link>
        <Link to="/favorites" className="card flex min-h-20 items-center gap-3 p-4">
          <span className="flex size-11 shrink-0 items-center justify-center rounded-[12px] bg-[#b4233c]/10 text-[#a3324a]">
            <Icon name="heart" className="size-[26px]" />
          </span>
          <span className="min-w-0 flex-1 truncate font-bold">{t('accountFavorites')}</span>
          <Icon name="chevron" className="size-5 text-muted" />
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
                  <span
                    className="flex size-9 items-center justify-center rounded-[12px] border"
                    style={{ color: item.tint, background: `${item.tint}1f`, borderColor: `${item.tint}24` }}
                  >
                    <Icon name={item.icon} className="size-5" />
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

const AVATAR_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
const AVATAR_MAX = 3072 * 1024;

/** F08/F09/F10 profile, avatar and email verification. */
export function ProfilePage() {
  const { t } = useTranslation();
  const me = useMe();
  return (
    <div className="mx-auto max-w-2xl">
      <PageHeader title={t('profileTitle')} subtitle={t('profileSubtitle')} back="/account" />
      <QueryView query={me} loading={<ListSkeleton rows={3} />}>
        {(user) => <ProfileForm key={user.id} user={user} />}
      </QueryView>
    </div>
  );
}

function ProfileForm({ user }: { user: NonNullable<ReturnType<typeof useMe>['data']> }) {
  const { t } = useTranslation();
  const toast = useToast();
  const errorMessage = useErrorMessage();
  const update = useUpdateProfile();
  const { upload, remove } = useAvatar();
  const email = useEmailVerification();
  const fileRef = useRef<HTMLInputElement>(null);
  const [first, setFirst] = useState(user.first_name ?? '');
  const [last, setLast] = useState(user.last_name ?? '');
  const [mail, setMail] = useState(user.email ?? '');
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [code, setCode] = useState('');
  const [codeSent, setCodeSent] = useState(false);
  const [avatarError, setAvatarError] = useState<string | null>(null);

  function submit(e: FormEvent) {
    e.preventDefault();
    const next: Record<string, string> = {};
    if (!first.trim() || !last.trim()) next.name = t('nameRequired');
    if (mail.trim() && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(mail.trim())) next.email = t('emailInvalid');
    setErrors(next);
    if (Object.keys(next).length) return;
    const patch: ProfilePatch = {};
    if (first.trim() !== (user.first_name ?? '')) patch.first_name = first.trim();
    if (last.trim() !== (user.last_name ?? '')) patch.last_name = last.trim();
    const newMail = mail.trim() || null;
    if (newMail !== (user.email ?? null)) patch.email = newMail;
    if (!Object.keys(patch).length) {
      toast.show(t('profileNoChanges'), 'info');
      return;
    }
    update.mutate(patch, {
      onSuccess: () => toast.show(t('profileSaved')),
      onError: (err) => {
        if (isApiError(err) && err.fieldErrors?.email?.[0]) setErrors({ email: err.fieldErrors.email[0] });
        else toast.show(errorMessage(err), 'error');
      },
    });
  }

  function onFile(file: File | undefined) {
    if (!file) return;
    setAvatarError(null);
    if (!AVATAR_TYPES.includes(file.type) || file.size > AVATAR_MAX) {
      setAvatarError(`${t('avatarChoose')}: JPG, PNG, WebP ≤ 3 MB`);
      return;
    }
    upload.mutate(file, {
      onSuccess: () => toast.show(t('avatarUpdated')),
      onError: (err) => setAvatarError(errorMessage(err)),
    });
  }

  return (
    <div className="flex flex-col gap-5">
      <section className="card flex flex-col items-center gap-3 p-5 sm:flex-row">
        <Img src={user.avatar_url} alt="" icon="user" className="size-24 rounded-full" />
        <div className="flex flex-col gap-2 sm:items-start">
          <input
            ref={fileRef}
            type="file"
            accept={AVATAR_TYPES.join(',')}
            className="sr-only"
            tabIndex={-1}
            aria-hidden="true"
            onChange={(e) => onFile(e.target.files?.[0])}
          />
          <div className="flex flex-wrap gap-2">
            <button
              type="button"
              className="btn-secondary btn-sm"
              onClick={() => fileRef.current?.click()}
              disabled={upload.isPending}
            >
              {upload.isPending ? <Spinner className="size-4" /> : <Icon name="camera" className="size-4" />}
              {t('avatarChoose')}
            </button>
            {user.avatar_url ? (
              <button
                type="button"
                className="btn-ghost text-danger"
                disabled={remove.isPending}
                onClick={() =>
                  remove.mutate(undefined, {
                    onSuccess: () => toast.show(t('avatarUpdated')),
                    onError: (err) => setAvatarError(errorMessage(err)),
                  })
                }
              >
                {t('avatarRemove')}
              </button>
            ) : null}
          </div>
          {avatarError ? (
            <p role="alert" className="text-sm text-danger">
              {avatarError}
            </p>
          ) : null}
          <p className="text-sm text-muted">{ltr(user.phone)}</p>
        </div>
      </section>

      <form onSubmit={submit} noValidate className="card flex flex-col gap-4 p-5">
        <div className="grid gap-4 sm:grid-cols-2">
          <TextField
            label={t('firstNameHint')}
            value={first}
            onChange={(e) => setFirst(e.target.value)}
            maxLength={100}
            autoComplete="given-name"
            error={errors.name}
          />
          <TextField
            label={t('lastNameHint')}
            value={last}
            onChange={(e) => setLast(e.target.value)}
            maxLength={100}
            autoComplete="family-name"
          />
        </div>
        <TextField
          label={t('emailLabel')}
          type="email"
          dir="ltr"
          optionalLabel={t('fieldOptional')}
          value={mail}
          onChange={(e) => setMail(e.target.value)}
          maxLength={255}
          autoComplete="email"
          error={errors.email}
        />
        {user.email ? (
          <div className="flex flex-wrap items-center gap-2 text-sm">
            {user.email_verified ? (
              <Chip tone="success">
                <Icon name="check" className="size-3.5" />
                {t('emailVerifiedLabel')}
              </Chip>
            ) : (
              <>
                <Chip tone="gold">{t('emailNotVerified')}</Chip>
                <button
                  type="button"
                  className="btn-ghost text-accent"
                  disabled={email.send.isPending}
                  onClick={() =>
                    email.send.mutate(undefined, {
                      onSuccess: () => setCodeSent(true),
                      onError: (err) => toast.show(errorMessage(err), 'error'),
                    })
                  }
                >
                  {t('emailVerifyAction')}
                </button>
              </>
            )}
          </div>
        ) : null}
        {codeSent && !user.email_verified ? (
          <div className="flex flex-col gap-2 rounded-chip bg-chip p-3">
            <TextField
              label={t('emailCodeTitle')}
              placeholder={t('emailCodeHint')}
              inputMode="numeric"
              dir="ltr"
              autoComplete="one-time-code"
              value={code}
              onChange={(e) => setCode(e.target.value.replace(/\D/g, '').slice(0, 8))}
            />
            <button
              type="button"
              className="btn-primary btn-sm self-start"
              disabled={code.length < 4 || email.verify.isPending}
              onClick={() =>
                email.verify.mutate(code, {
                  onSuccess: () => {
                    toast.show(t('emailVerified'));
                    setCodeSent(false);
                  },
                  onError: (err) => toast.show(errorMessage(err), 'error'),
                })
              }
            >
              {t('confirm')}
            </button>
          </div>
        ) : null}
        <button
          type="submit"
          className="btn-primary sm:self-end"
          disabled={update.isPending}
          aria-busy={update.isPending}
        >
          {update.isPending ? <Spinner className="size-4" /> : null}
          {t('save')}
        </button>
      </form>
    </div>
  );
}

/** F46: language (local + PATCH me), theme (local), display currency (PATCH me). */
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

  const defaultCurrency = currencies.data?.find((c) => c.is_default);
  return (
    <div className="mx-auto max-w-2xl">
      <PageHeader title={t('settingsTitle')} subtitle={t('preferencesTitle')} back="/account" />
      <div className="flex flex-col gap-4">
        <fieldset className="card p-5">
          <legend className="sr-only">{t('languageLabel')}</legend>
          <p className="font-bold">{t('languageLabel')}</p>
          <p className="mb-3 text-sm text-muted">{t('languageHelper')}</p>
          <div className="grid grid-cols-2 gap-2">
            {(['ar', 'en'] as const).map((l) => (
              <label
                key={l}
                lang={l}
                className={`btn-secondary cursor-pointer has-[:focus-visible]:outline-3 has-[:focus-visible]:outline-gold ${lang === l ? 'border-primary bg-primary text-on-primary' : ''}`}
              >
                <input
                  type="radio"
                  name="language"
                  className="sr-only"
                  checked={lang === l}
                  onChange={() => changeLanguage(l)}
                />
                {l === 'ar' ? t('languageArabic') : t('languageEnglish')}
              </label>
            ))}
          </div>
        </fieldset>
        <fieldset className="card p-5">
          <legend className="sr-only">{t('themeLabel')}</legend>
          <p className="font-bold">{t('themeLabel')}</p>
          <p className="mb-3 text-sm text-muted">{t('themeHelper')}</p>
          <div className="grid grid-cols-2 gap-2">
            {(['light', 'dark'] as const).map((m) => (
              <label
                key={m}
                className={`btn-secondary cursor-pointer has-[:focus-visible]:outline-3 has-[:focus-visible]:outline-gold ${theme === m ? 'border-primary bg-primary text-on-primary' : ''}`}
              >
                <input
                  type="radio"
                  name="theme"
                  className="sr-only"
                  checked={theme === m}
                  onChange={() => setPreference(m)}
                />
                {m === 'light' ? t('themeLight') : t('themeDark')}
              </label>
            ))}
          </div>
        </fieldset>
        <div className="card p-5">
          <label htmlFor="currency" className="font-bold">
            {t('currencyLabel')}
          </label>
          <p className="mb-3 text-sm text-muted">{t('currencyHelper')}</p>
          <select
            id="currency"
            className="input"
            disabled={!currencies.data || !me.data || update.isPending}
            value={me.data?.display_currency?.id ?? ''}
            onChange={(e) => {
              const id = e.target.value ? Number(e.target.value) : null;
              update.mutate(
                { display_currency_id: id },
                {
                  onSuccess: () => toast.show(t('currencySaved')),
                  onError: (err) => toast.show(errorMessage(err), 'error'),
                },
              );
            }}
          >
            <option value="">{t('currencyDefault', { code: defaultCurrency?.code ?? '' })}</option>
            {currencies.data?.map((c) => (
              <option key={c.id} value={c.id}>
                {`${c.name} (${c.code})`}
              </option>
            ))}
          </select>
        </div>
      </div>
    </div>
  );
}
