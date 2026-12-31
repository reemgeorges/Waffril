import { useTranslation } from 'react-i18next';
import logo from '@resources/assets/brand/waffrli_mark.png';
import { safeWhatsappUrl } from '@/features/plus/api';
import { Icon, type IconName } from '@/shared/ui/Icon';
import { EmptyState, ListSkeleton, useErrorMessage } from '@/shared/ui/kit';
import { ErrorState } from '@/shared/ui/states';
import { useToast } from '@/shared/ui/Toast';
import { WhatsappMark } from '@/shared/ui/WhatsappMark';
import { supportNumbers, useSupportContacts, type SupportContacts } from './api';
import { ContentHeader } from './ContentPages';

interface Row {
  key: string;
  icon: IconName | 'whatsapp';
  label: string;
  value: string;
  ltr?: boolean;
  /** Opens the dialer, WhatsApp or the mail app; without it the row copies its value. */
  href?: string;
}

const E164 = /^\+[1-9]\d{6,14}$/;
const EMAIL = /^[^@\s]+@[^@\s]+\.[^@\s]+$/;

/**
 * As the app's contact information: only what the admins configured (`GET auth/support`), each row
 * opening its app or copying its text. Nothing is invented; without anything the page says so.
 */
export function ContactPage() {
  const { t } = useTranslation();
  const query = useSupportContacts();
  const errorMessage = useErrorMessage();
  const toast = useToast();
  const rows = query.data ? contactRows(query.data, t) : [];

  async function copy(value: string) {
    try {
      await navigator.clipboard.writeText(value);
      toast.show(t('contactCopied'));
    } catch {
      toast.show(t('errorGeneric'), 'error');
    }
  }

  return (
    <section className="mx-auto max-w-2xl">
      <ContentHeader title={t('contactInfoTitle')} />
      <img src={logo} alt="" className="mx-auto mb-6 h-24 w-auto" />
      {query.isPending ? (
        <ListSkeleton rows={3} className="h-16" />
      ) : query.isError ? (
        <ErrorState message={errorMessage(query.error)} onRetry={() => void query.refetch()} />
      ) : rows.length === 0 ? (
        <EmptyState title={t('contactEmptyTitle')} body={t('contentEmptyBody')} />
      ) : (
        <ul className="flex flex-col gap-2">
          {rows.map((row) => {
            const body = (
              <>
                {row.icon === 'whatsapp' ? (
                  <WhatsappMark className="size-6 shrink-0" />
                ) : (
                  <Icon name={row.icon} className="size-6 shrink-0 text-accent" />
                )}
                <span className="min-w-0 flex-1">
                  <span className="block text-xs text-muted">{row.label}</span>
                  <span className="block font-semibold break-words" dir={row.ltr ? 'ltr' : undefined}>
                    <span className={row.ltr ? 'rtl:block rtl:text-right' : ''}>{row.value}</span>
                  </span>
                </span>
                <Icon name={row.href ? 'chevron' : 'copy'} className="size-[18px] shrink-0 text-muted" />
              </>
            );
            const look =
              'card flex min-h-16 w-full items-center gap-3 rounded-[20px] px-4 py-3 text-start hover:shadow-md';
            return (
              <li key={row.key}>
                {row.href ? (
                  <a
                    href={row.href}
                    className={look}
                    {...(row.icon === 'whatsapp' ? { target: '_blank', rel: 'noopener noreferrer' } : {})}
                  >
                    {body}
                  </a>
                ) : (
                  <button
                    type="button"
                    className={look}
                    aria-label={`${t('contactCopy')}: ${row.label}`}
                    onClick={() => void copy(row.value)}
                  >
                    {body}
                  </button>
                )}
              </li>
            );
          })}
        </ul>
      )}
    </section>
  );
}

function contactRows(data: SupportContacts, t: (key: string) => string): Row[] {
  const rows: Row[] = [];
  for (const n of supportNumbers(data)) {
    // The older single WhatsApp field is a chat only; every number of the list can also be called.
    const chatOnly = !data.support_phones?.length && n.is_whatsapp && n.phone !== data.support_phone;
    if (!chatOnly)
      rows.push({
        key: `phone-${n.phone}`,
        icon: 'phone',
        label: n.label ?? t('contactPhone'),
        value: n.phone,
        ltr: true,
        ...(E164.test(n.phone) ? { href: `tel:${n.phone}` } : {}),
      });
    if (n.is_whatsapp) {
      const chat = safeWhatsappUrl(n.whatsapp_url) ?? (E164.test(n.phone) ? `https://wa.me/${n.phone.slice(1)}` : null);
      if (chat)
        rows.push({
          key: `whatsapp-${n.phone}`,
          icon: 'whatsapp',
          label: n.label ?? t('contactWhatsapp'),
          value: n.phone,
          ltr: true,
          href: chat,
        });
    }
  }
  if (data.support_email && EMAIL.test(data.support_email))
    rows.push({
      key: 'email',
      icon: 'mail',
      label: t('contactEmail'),
      value: data.support_email,
      ltr: true,
      href: `mailto:${data.support_email}`,
    });
  const office = data.company?.head_office_location;
  if (office) rows.push({ key: 'office', icon: 'pin', label: t('contactHeadOffice'), value: office });
  const register = data.company?.commercial_registration_details;
  if (register) rows.push({ key: 'register', icon: 'shield', label: t('contactCommercialRegister'), value: register });
  return rows;
}
