import { Link } from 'react-router';
import { useTranslation } from 'react-i18next';
import { EmptyState } from '@/shared/ui/states';

export function NotFoundPage() {
  const { t } = useTranslation();
  return (
    <section>
      <EmptyState
        headingLevel={1}
        title={t('notFoundTitle')}
        body={t('notFoundBody')}
        action={
          <Link to="/" className="btn-primary">
            {t('backHome')}
          </Link>
        }
      />
    </section>
  );
}
