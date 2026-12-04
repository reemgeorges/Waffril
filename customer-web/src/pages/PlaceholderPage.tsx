import { useTranslation } from 'react-i18next';
import { EmptyState } from '@/shared/ui/states';

/** Protected sections that arrive in later milestones (M2+). */
export function PlaceholderPage({ titleKey }: { titleKey: string }) {
  const { t } = useTranslation();
  return (
    <section aria-labelledby="page-title">
      <h1 id="page-title" className="text-2xl font-bold">
        {t(titleKey)}
      </h1>
      <EmptyState title={t('placeholderTitle')} body={t('placeholderBody')} />
    </section>
  );
}
