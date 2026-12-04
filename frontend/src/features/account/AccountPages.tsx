import { useRef, useState, type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { isApiError } from '@/shared/api/errors';
import { useAuth } from '@/shared/auth/AuthProvider';
import { ltr } from '@/shared/format/format';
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

/** F08 account hub. */
export function AccountPage() {
  const { t } = useTranslation();
  const me = useMe();
  const membership = usePlusMembership();
  const { logout } = useAuth();
  const [confirm, setConfirm] = useState(false);
  const isPlus = membership.data?.status === 'active';
  const items: { to: string; icon: IconName; label: string; sub?: string }[] = [
    { to: '/account/profile', icon: 'user', label: t('accountEditProfile') },
    { to: '/account/addresses', icon: 'pin', label: t('accountAddresses') },
    { to: '/favorites', icon: 'heart', label: t('accountFavorites'), sub: t('accountFavoritesSubtitle') },
    { to: '/wallet', icon: 'wallet', label: t('accountWallet'), sub: t('walletSubtitle') },
    { to: '/plus', icon: 'crown', label: t('accountPlus'), sub: t('accountPlusSubtitle') },
    { to: '/notifications', icon: 'bell', label: t('notifications') },
    { to: '/account/settings', icon: 'settings', label: t('settingsTitle') },
    { to: '/terms', icon: 'doc', label: t('contentTermsTitle') },
    { to: '/faq', icon: 'help', label: t('contentFaqTitle') },
  ];
  return (
    <div className="mx-auto max-w-3xl">
      <section className="mb-5 flex items-center gap-4 rounded-dialog bg-hero p-5 text-on-hero">
        <Img
          src={me.data?.avatar_url}
          alt=""
          icon="user"
          className="size-16 shrink-0 rounded-full border-2 border-on-hero/30"
        />
        <div className="min-w-0 flex-1">
          <h1 className="truncate text-xl font-bold">
            {me.data ? t('accountGreeting', { name: me.data.first_name ?? '' }) : t('navAccount')}
          </h1>
          <p className="text-on-hero/80">{me.data ? ltr(me.data.phone) : t('accountSubtitle')}</p>
          {isPlus ? (
            <span className="mt-1 inline-block">
              <Chip tone="gold">
                <Icon name="crown" className="size-3.5" />
                {t('accountPlusMember')}
              </Chip>
            </span>
          ) : null}
        </div>
      </section>
      {!isPlus ? (
        <Link to="/plus" className="card mb-5 flex items-center gap-3 border-gold/60 p-4 hover:shadow-md">
          <span className="rounded-chip bg-gold p-2 text-on-gold">
            <Icon name="crown" />
          </span>
          <div className="flex-1">
            <p className="font-bold">{t('plusTitle')}</p>
            <p className="text-sm text-muted">{t('plusBody')}</p>
          </div>
          <span className="font-semibold text-accent">{t('plusCta')}</span>
        </Link>
      ) : null}
      <nav aria-label={t('navAccount')} className="card overflow-hidden">
        <ul className="divide-y divide-line">
          {items.map((item) => (
            <li key={item.to}>
              <Link to={item.to} className="flex min-h-14 items-center gap-3 px-4 py-3 hover:bg-chip">
                <Icon name={item.icon} className="text-accent" />
                <span className="flex-1">
                  <span className="block font-semibold">{item.label}</span>
                  {item.sub ? <span className="block text-sm text-muted">{item.sub}</span> : null}
                </span>
                <Icon name="chevron" className="size-4 text-muted" />
              </Link>
            </li>
          ))}
          <li>
            <button
              type="button"
              className="flex min-h-14 w-full items-center gap-3 px-4 py-3 text-start font-semibold text-danger hover:bg-chip"
              onClick={() => setConfirm(true)}
            >
              <Icon name="logout" />
              {t('logout')}
            </button>
          </li>
        </ul>
      </nav>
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
