import { Link } from 'react-router';
import { useTranslation } from 'react-i18next';
import { useAuth } from '@/shared/auth/AuthProvider';

const FEATURES = [
  ['landingFeatureStoresTitle', 'landingFeatureStoresBody'],
  ['landingFeatureCartTitle', 'landingFeatureCartBody'],
  ['landingFeatureTrackTitle', 'landingFeatureTrackBody'],
] as const;

export function LandingPage() {
  const { t } = useTranslation();
  const { status } = useAuth();
  return (
    <div className="flex flex-col gap-8">
      <section
        className="overflow-hidden rounded-dialog bg-hero px-6 py-10 text-on-hero md:px-12 md:py-16"
        aria-labelledby="landing-title"
      >
        <p className="mb-2 font-semibold text-gold">{t('landingEyebrow')}</p>
        <h1 id="landing-title" className="max-w-2xl text-3xl leading-snug font-bold md:text-4xl">
          {t('launchTitle')}
        </h1>
        <p className="mt-3 max-w-xl whitespace-pre-line text-on-hero/85 md:text-lg">{t('launchSubtitle')}</p>
        {status !== 'authenticated' ? (
          <Link to="/login" className="btn-primary mt-6 bg-gold text-on-gold">
            {t('landingCta')}
          </Link>
        ) : null}
      </section>
      <ul className="grid gap-4 md:grid-cols-3">
        {FEATURES.map(([title, body]) => (
          <li key={title} className="card p-5">
            <h2 className="text-lg font-bold">{t(title)}</h2>
            <p className="mt-1 text-muted">{t(body)}</p>
          </li>
        ))}
      </ul>
    </div>
  );
}
