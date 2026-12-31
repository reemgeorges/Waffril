import { useQueryClient } from '@tanstack/react-query';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Navigate, useNavigate, useSearchParams } from 'react-router';
import loginDark from '@resources/assets/images/auth/login_dark.webp';
import loginLight from '@resources/assets/images/auth/login_light.webp';
import otpDark from '@resources/assets/images/auth/otp_dark.webp';
import otpLight from '@resources/assets/images/auth/otp_light.webp';
import { useTheme } from '@/shared/theme/ThemeProvider';
import { authClient } from '@/app/api';
import { isApiError } from '@/shared/api/errors';
import { useAuth } from '@/shared/auth/AuthProvider';
import { safeNext } from '@/shared/auth/safe-next';
import { durationLabel, ltr } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { normalizeSyrianMobile } from '@/shared/phone/normalize';
import { supportNumbers, useSupportContacts } from '@/features/content/api';
import { safeWhatsappUrl } from '@/features/plus/api';
import { WhatsappMark } from '@/shared/ui/WhatsappMark';
import { SupportContactsCard } from '@/features/content/SupportContacts';
import { ConfirmDialog } from '@/shared/ui/Dialog';
import { TextField } from '@/shared/ui/Field';
import { useErrorMessage } from '@/shared/ui/kit';
import { Spinner } from '@/shared/ui/states';
import { useToast } from '@/shared/ui/Toast';

/** 2026-12-20: Syrian mobile numbers only (+963); the server enforces the same rule. */
export const SYRIA_DIAL_CODE = '963';

type Purpose = 'login' | 'recovery';
type Step =
  | { name: 'phone' }
  | { name: 'otp'; phone: string; purpose: Purpose; expiresAt: number; resendAt: number }
  | { name: 'register' };

const CODE_LENGTH = 6;

function useNow(active: boolean): number {
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    if (!active) return;
    const id = setInterval(() => setNow(Date.now()), 1000);
    return () => clearInterval(id);
  }, [active]);
  return now;
}

function mmss(seconds: number): string {
  const s = Math.max(0, Math.ceil(seconds));
  return ltr(`${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`);
}

/** Like useErrorMessage, but a throttled code request shows the wait (otpCooldown), as in the app. */
function useOtpErrorMessage() {
  const { t } = useTranslation();
  const errorMessage = useErrorMessage();
  return (error: unknown): string =>
    isApiError(error) && error.kind === 'rateLimited' && error.retryAfter
      ? t('otpCooldown', { time: durationLabel(t, error.retryAfter) })
      : errorMessage(error);
}

/**
 * F02–F05: phone → OTP → (registration) and the 409 recovery path.
 * Tokens never reach the browser: verify/register go through `/bff/auth/*`.
 * There is no development bypass of any kind.
 */
export function LoginPage() {
  const { t } = useTranslation();
  const { status, session, sessionEnded, acknowledgeSessionEnded } = useAuth();
  const [params] = useSearchParams();
  const next = safeNext(params.get('next'));
  const [step, setStep] = useState<Step>(() => ({ name: 'phone' }));

  // A registration started before a reload continues at the name step.
  useEffect(() => {
    if (session?.registrationPending && step.name === 'phone') setStep({ name: 'register' });
  }, [session?.registrationPending, step.name]);

  if (status === 'authenticated') return <Navigate to={next} replace />;

  return (
    <section className="mx-auto w-full max-w-md" aria-labelledby="login-title">
      <div className="card overflow-hidden rounded-[24px]">
        {/* The app's approved auth design: the artwork band, then the eyebrow with the three-step
            progress, the title and a gold divider on the page colour. */}
        <AuthArt step={step.name} />
        <div className="relative bg-gradient-to-b from-accent/5 to-transparent px-6 pt-5 text-center">
          <div className="flex items-center justify-center gap-3">
            <p className="text-sm font-semibold text-accent">
              {step.name === 'otp' && step.purpose === 'recovery' ? t('recoveryTitle') : t('authEyebrow')}
            </p>
            <span aria-hidden="true" className="flex gap-1">
              {[1, 2, 3].map((n) => {
                const current = step.name === 'phone' ? 1 : step.name === 'otp' ? 2 : 3;
                return (
                  <span
                    key={n}
                    className={`h-1 w-5 rounded-full ${n < current ? 'bg-primary' : n === current ? 'bg-gold' : 'bg-line'}`}
                  />
                );
              })}
            </span>
          </div>
          <h1 id="login-title" className="mt-2 text-[22px] font-bold">
            {step.name === 'register' ? t('registerTitle') : step.name === 'otp' ? t('otpTitle') : t('loginTitle')}
          </h1>
          <span aria-hidden="true" className="mx-auto mt-2 block h-0.5 w-12 rounded-full bg-gold" />
        </div>
        <div className="p-6">
          {sessionEnded && step.name === 'phone' ? (
            <p role="alert" className="mb-4 rounded-chip bg-chip p-3 text-sm">
              {t('sessionEnded')}
            </p>
          ) : null}
          {step.name === 'phone' ? (
            <PhoneStep
              onSent={(phone, purpose, r) => {
                acknowledgeSessionEnded();
                setStep({
                  name: 'otp',
                  phone,
                  purpose,
                  expiresAt: Date.now() + r.expires_in * 1000,
                  resendAt: Date.now() + r.resend_in * 1000,
                });
              }}
            />
          ) : step.name === 'otp' ? (
            <OtpStep
              key={`${step.phone}-${step.purpose}`}
              step={step}
              next={next}
              onChangeNumber={() => setStep({ name: 'phone' })}
              onRegistrationRequired={() => setStep({ name: 'register' })}
              onResent={(r) =>
                setStep({
                  ...step,
                  expiresAt: Date.now() + r.expires_in * 1000,
                  resendAt: Date.now() + r.resend_in * 1000,
                })
              }
              onRecoveryStarted={(r) =>
                setStep({
                  ...step,
                  purpose: 'recovery',
                  expiresAt: Date.now() + r.expires_in * 1000,
                  resendAt: Date.now() + r.resend_in * 1000,
                })
              }
            />
          ) : (
            <RegisterStep next={next} onRestart={() => setStep({ name: 'phone' })} />
          )}
        </div>
      </div>
    </section>
  );
}

interface OtpSent {
  expires_in: number;
  resend_in: number;
}

function PhoneStep({ onSent }: { onSent: (phone: string, purpose: Purpose, r: OtpSent) => void }) {
  const { t } = useTranslation();
  const errorMessage = useOtpErrorMessage();
  const [value, setValue] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault();
    const phone = normalizeSyrianMobile(value);
    if (!phone) {
      setError(t('phoneSyrianOnly'));
      return;
    }
    setError(null);
    setBusy(true);
    try {
      const r = await authClient.requestOtp(phone);
      onSent(phone, 'login', r);
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setBusy(false);
    }
  }

  return (
    <form onSubmit={(e) => void submit(e)} noValidate className="flex flex-col gap-4">
      <p className="text-muted">{t('loginHelper')}</p>
      <div className="flex flex-col gap-1.5">
        <span id="phone-label" className="text-sm font-semibold">
          {t('phoneHint')}
        </span>
        {/* One field, as in the app: the flag and the fixed code, a line, then the number. */}
        <div dir="ltr" className="input flex items-center gap-0 p-0 focus-within:outline-3 focus-within:outline-gold">
          <span
            className="flex shrink-0 items-center gap-2 border-line px-3 font-semibold border-e"
            aria-label={t('countryName', { code: 'SY' })}
          >
            <SyriaFlag />
            {`+${SYRIA_DIAL_CODE}`}
          </span>
          <input
            aria-labelledby="phone-label"
            aria-invalid={error ? true : undefined}
            aria-describedby={error ? 'phone-error' : undefined}
            className="min-h-11 min-w-0 flex-1 bg-transparent px-3 outline-none"
            type="tel"
            inputMode="tel"
            autoComplete="tel-national"
            dir="ltr"
            value={value}
            onChange={(e) => setValue(e.target.value)}
            placeholder={t('phonePlaceholder')}
          />
        </div>
        {error ? (
          <p id="phone-error" role="alert" className="text-sm text-danger">
            {error}
          </p>
        ) : null}
      </div>
      <button type="submit" className="btn-primary" disabled={busy} aria-busy={busy}>
        {busy ? <Spinner className="size-4" /> : null}
        {busy ? t('authSending') : t('loginSubmit')}
      </button>
      <SupportContactsCard compact />
    </form>
  );
}

function OtpStep({
  step,
  next,
  onChangeNumber,
  onRegistrationRequired,
  onResent,
  onRecoveryStarted,
}: {
  step: Extract<Step, { name: 'otp' }>;
  next: string;
  onChangeNumber: () => void;
  onRegistrationRequired: () => void;
  onResent: (r: OtpSent) => void;
  onRecoveryStarted: (r: OtpSent) => void;
}) {
  const { t } = useTranslation();
  const errorMessage = useOtpErrorMessage();
  const toast = useToast();
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const { refresh } = useAuth();
  const now = useNow(true);
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [recoveryOffer, setRecoveryOffer] = useState(false);
  const inputRef = useRef<HTMLInputElement>(null);
  const submitted = useRef('');

  const resendIn = (step.resendAt - now) / 1000;
  const expired = now >= step.expiresAt;

  async function verify(value: string) {
    if (value.length !== CODE_LENGTH) {
      setError(t('otpIncomplete'));
      return;
    }
    if (Date.now() >= step.expiresAt) {
      setError(t('otpExpired'));
      return;
    }
    setBusy(true);
    setError(null);
    try {
      const result =
        step.purpose === 'recovery'
          ? await authClient.verifyRecovery(step.phone, value)
          : await authClient.verifyOtp(step.phone, value);
      if (result.status === 'registration_required') {
        await refresh();
        onRegistrationRequired();
        return;
      }
      queryClient.removeQueries({ predicate: (q) => q.queryKey[0] !== 'public' });
      await refresh();
      void navigate(next, { replace: true });
    } catch (e) {
      // 409 = closed account: recoverable within 30 days, unless it is closed for good (its message says so).
      if (isApiError(e) && e.status === 409 && e.code !== 'account_closed' && step.purpose === 'login') {
        setRecoveryOffer(true);
      } else {
        setError(errorMessage(e));
      }
      setCode('');
      submitted.current = '';
      inputRef.current?.focus();
    } finally {
      setBusy(false);
    }
  }

  async function resend() {
    setError(null);
    try {
      const r =
        step.purpose === 'recovery'
          ? await authClient.requestRecovery(step.phone)
          : await authClient.requestOtp(step.phone);
      onResent(r);
      setCode('');
      toast.show(t('otpResent'));
    } catch (e) {
      setError(errorMessage(e));
    }
  }

  async function startRecovery() {
    setRecoveryOffer(false);
    try {
      const r = await authClient.requestRecovery(step.phone);
      setCode('');
      onRecoveryStarted(r);
    } catch (e) {
      setError(errorMessage(e));
    }
  }

  return (
    <form
      onSubmit={(e) => {
        e.preventDefault();
        void verify(code);
      }}
      noValidate
      className="flex flex-col gap-4"
    >
      <p className="text-muted">{t('otpSentTo', { phone: ltr(step.phone) })}</p>
      <div className="flex flex-col gap-1.5">
        <label htmlFor="otp" className="text-sm font-semibold">
          {t('emailCodeHint')}
        </label>
        <input
          ref={inputRef}
          id="otp"
          dir="ltr"
          className="input text-center font-mono text-2xl tracking-[0.6em]"
          inputMode="numeric"
          autoComplete="one-time-code"
          pattern="[0-9]*"
          maxLength={CODE_LENGTH}
          autoFocus
          value={code}
          aria-invalid={error ? true : undefined}
          aria-describedby={error ? 'otp-error' : undefined}
          onChange={(e) => {
            const digits = e.target.value
              .replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x0660))
              .replace(/\D/g, '')
              .slice(0, CODE_LENGTH);
            setCode(digits);
            // Auto-submit on the sixth digit (also after paste or SMS autofill).
            if (digits.length === CODE_LENGTH && submitted.current !== digits && !busy) {
              submitted.current = digits;
              void verify(digits);
            }
          }}
        />
        {error || expired ? (
          <p id="otp-error" role="alert" className="text-sm text-danger">
            {error ?? t('otpExpired')}
          </p>
        ) : null}
      </div>
      <button type="submit" className="btn-primary" disabled={busy || expired} aria-busy={busy}>
        {busy ? <Spinner className="size-4" /> : null}
        {busy ? t('authVerifying') : t('otpSubmit')}
      </button>
      <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
        <button type="button" className="btn-ghost text-accent" onClick={onChangeNumber}>
          {t('changeNumber')}
        </button>
        {resendIn > 0 ? (
          <span className="text-muted" aria-live="off">
            {t('otpResendIn', { time: mmss(resendIn) })}
          </span>
        ) : (
          <button type="button" className="btn-ghost text-accent" onClick={() => void resend()}>
            {t('otpResend')}
          </button>
        )}
      </div>
      <OtpHelp phone={step.phone} />
      <ConfirmDialog
        open={recoveryOffer}
        onOpenChange={setRecoveryOffer}
        title={t('recoveryTitle')}
        body={t('recoveryBody')}
        confirmLabel={t('recoverAction')}
        onConfirm={() => void startRecovery()}
      />
    </form>
  );
}

function RegisterStep({ next, onRestart }: { next: string; onRestart: () => void }) {
  const { t } = useTranslation();
  const errorMessage = useErrorMessage();
  const navigate = useNavigate();
  const { refresh } = useAuth();
  const [first, setFirst] = useState('');
  const [last, setLast] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [expired, setExpired] = useState(false);
  const [busy, setBusy] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (expired) {
      onRestart();
      return;
    }
    if (!first.trim() || !last.trim()) {
      setError(t('nameRequired'));
      return;
    }
    setBusy(true);
    setError(null);
    try {
      await authClient.register({ first_name: first.trim(), last_name: last.trim(), language: currentLanguage() });
      await refresh();
      void navigate(next, { replace: true });
    } catch (e) {
      // 422 without field errors = the single-use registration session expired.
      if (isApiError(e) && e.status === 422 && !e.fieldErrors) setExpired(true);
      setError(errorMessage(e));
    } finally {
      setBusy(false);
    }
  }

  return (
    <form onSubmit={(e) => void submit(e)} noValidate className="flex flex-col gap-4">
      <p className="text-muted">{t('registerSubtitle')}</p>
      <TextField
        label={t('firstNameHint')}
        value={first}
        onChange={(e) => setFirst(e.target.value)}
        maxLength={100}
        autoComplete="given-name"
        required
      />
      <TextField
        label={t('lastNameHint')}
        value={last}
        onChange={(e) => setLast(e.target.value)}
        maxLength={100}
        autoComplete="family-name"
        required
      />
      {error ? (
        <p role="alert" className="text-sm text-danger">
          {error}
        </p>
      ) : null}
      <button type="submit" className="btn-primary" disabled={busy} aria-busy={busy}>
        {busy ? <Spinner className="size-4" /> : null}
        {busy ? t('authSavingProfile') : expired ? t('verifyAgain') : t('registerSubmit')}
      </button>
    </form>
  );
}

/** The app's delay before the help appears: most codes arrive sooner. */
const HELP_DELAY_MS = 15_000;

/** "Didn't receive the code?": a WhatsApp chat with support naming the number, never a code. */
function OtpHelp({ phone }: { phone: string }) {
  const { t } = useTranslation();
  const support = useSupportContacts();
  const [due, setDue] = useState(false);
  useEffect(() => {
    const id = setTimeout(() => setDue(true), HELP_DELAY_MS);
    return () => clearTimeout(id);
  }, []);
  const chat = support.data
    ? supportNumbers(support.data)
        .map((n) => safeWhatsappUrl(n.whatsapp_url))
        .find(Boolean)
    : null;
  if (!due || !chat) return null;
  const url = new URL(chat);
  url.searchParams.set('text', t('otpSupportMessage', { phone }));
  return (
    <div className="flex flex-wrap items-center justify-center gap-x-2 border-t border-line pt-3 text-sm">
      <span className="text-muted">{t('otpSupportQuestion')}</span>
      <a
        href={url.toString()}
        target="_blank"
        rel="noopener noreferrer"
        className="inline-flex min-h-11 items-center gap-1.5 font-semibold text-accent underline-offset-4 hover:underline"
      >
        <WhatsappMark className="size-5" />
        {t('otpSupportAction')}
      </a>
    </div>
  );
}

function SyriaFlag() {
  const star = 'm0-2.4.6 1.7h1.8L.9.4l.6 1.8L0 1.1l-1.5 1.1.6-1.8L-2.4-.7h1.8z';
  return (
    <svg aria-hidden="true" viewBox="0 0 30 20" className="h-[18px] w-[27px] rounded-[3px]">
      <rect width="30" height="20" fill="#fff" />
      <rect width="30" height="6.7" fill="#007a3d" />
      <rect y="13.3" width="30" height="6.7" fill="#000" />
      {[8, 15, 22].map((x) => (
        <path key={x} d={star} transform={`translate(${x} 10)`} fill="#ce1126" />
      ))}
    </svg>
  );
}

/** The app's header artwork band (login for phone/register, the code artwork for the OTP step). */
function AuthArt({ step }: { step: Step['name'] }) {
  const { theme } = useTheme();
  const otp = step === 'otp';
  const src = otp ? (theme === 'dark' ? otpDark : otpLight) : theme === 'dark' ? loginDark : loginLight;
  return (
    <img
      src={src}
      alt=""
      width={otp ? 853 : 941}
      height={otp ? 686 : 684}
      className="block w-full"
      style={{ aspectRatio: otp ? '853 / 686' : '941 / 684' }}
    />
  );
}
