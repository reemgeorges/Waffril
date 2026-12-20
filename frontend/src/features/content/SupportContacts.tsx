import { useTranslation } from 'react-i18next';
import { ltr } from '@/shared/format/format';
import { safeWhatsappUrl } from '@/features/plus/api';
import { supportNumbers, useSupportContacts } from './api';

/** 2026-12-20 — the active support numbers (and e-mail) configured by the admins; hidden when none. */

const telHref = (phone: string) => (/^\+[1-9]\d{6,14}$/.test(phone) ? `tel:${phone}` : null);

export function SupportContactsCard({ compact = false }: { compact?: boolean }) {
  const { t } = useTranslation();
  const query = useSupportContacts();
  if (!query.isSuccess) return null;
  const numbers = supportNumbers(query.data);
  const email = query.data.support_email ?? null;
  if (numbers.length === 0 && !email) return null;
  return (
    <section aria-labelledby="support-contacts-title" className={compact ? 'mt-6' : 'card mt-6 p-4'}>
      <h2 id="support-contacts-title" className="text-sm font-bold">
        {t('supportContactsTitle')}
      </h2>
      <ul className="mt-2 flex flex-col gap-2">
        {numbers.map((n) => {
          const tel = telHref(n.phone);
          const wa = safeWhatsappUrl(n.whatsapp_url);
          return (
            <li key={n.phone} className="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
              {n.label ? <span className="text-muted">{n.label}</span> : null}
              {tel ? (
                <a href={tel} className="font-semibold underline" dir="ltr">
                  {ltr(n.phone)}
                </a>
              ) : (
                <span dir="ltr">{ltr(n.phone)}</span>
              )}
              {wa ? (
                <a href={wa} target="_blank" rel="noopener noreferrer" className="text-accent underline">
                  {t('supportWhatsapp')}
                </a>
              ) : n.is_whatsapp ? (
                <span className="text-muted">{t('supportWhatsapp')}</span>
              ) : null}
            </li>
          );
        })}
        {email ? (
          <li className="text-sm">
            <a href={`mailto:${email}`} className="underline" dir="ltr">
              {email}
            </a>
          </li>
        ) : null}
      </ul>
    </section>
  );
}
