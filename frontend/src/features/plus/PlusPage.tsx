import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { PlusCycle, PlusPlan, StoreDiscount } from '@/shared/api/types';
import { formatDate, formatDateTime, formatPercent, localized, percentNumber } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { ConfirmDialog } from '@/shared/ui/Dialog';
import { TextArea } from '@/shared/ui/Field';
import { Icon } from '@/shared/ui/Icon';
import { Chip, EmptyState, ListSkeleton, PageHeader, useErrorMessage } from '@/shared/ui/kit';
import { ErrorState } from '@/shared/ui/states';
import { useToast } from '@/shared/ui/Toast';
import {
  safeWhatsappUrl,
  useEligibleDiscounts,
  usePlusMembership,
  usePlusPlans,
  usePlusRequests,
  useSubmitPlusRequest,
  type PlusRequestType,
} from './api';

/** F31–F33: membership, plans, requests (admin-approved, paid outside the app), discounts. */
export function PlusPage() {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const plans = usePlusPlans();
  const membership = usePlusMembership();
  const requests = usePlusRequests();
  const eligible = useEligibleDiscounts();
  const errorMessage = useErrorMessage();
  const [request, setRequest] = useState<{ type: PlusRequestType; plan?: PlusPlan } | null>(null);

  if (plans.isPending || membership.isPending) return <ListSkeleton rows={3} className="h-40" />;
  if (plans.isError) return <ErrorState message={errorMessage(plans.error)} onRetry={() => void plans.refetch()} />;
  if (membership.isError)
    return <ErrorState message={errorMessage(membership.error)} onRetry={() => void membership.refetch()} />;

  const m = membership.data;
  const program = plans.data.program;
  const pending = requests.data?.find((r) => r.status === 'pending');
  const latest = requests.data?.[0];
  const whatsapp = safeWhatsappUrl(program?.subscription?.whatsapp_url);
  const active = m?.status === 'active';

  return (
    <div className="mx-auto max-w-4xl">
      <PageHeader title={t('plusScreenTitle')} subtitle={t('plusScreenSubtitle')} back="/account" />

      {pending ? (
        <Banner
          tone="gold"
          title={t('plusPendingTitle')}
          body={t('plusPendingRequestNote', { type: pending.type_label })}
        />
      ) : latest?.status === 'rejected' && !active ? (
        <Banner tone="danger" title={t('plusRejectedTitle')} body={latest.admin_note ?? ''} />
      ) : null}

      {m && active && m.current_cycle ? (
        <ActiveMembership
          cycle={m.current_cycle}
          planName={m.plan?.name ?? m.current_cycle.plan_label ?? ''}
          next={m.next_cycle}
        />
      ) : m && !active ? (
        <Banner
          tone="muted"
          title={m.status === 'stopped' ? t('plusStoppedTitle') : t('plusExpiredTitle')}
          body={m.status_label}
        />
      ) : (
        <section className="mb-5 rounded-dialog bg-hero p-6 text-on-hero">
          <Icon name="crown" className="size-10 text-gold" />
          <h2 className="mt-2 text-2xl font-bold">{t('plusIntroTitle')}</h2>
          <p className="text-on-hero/85">{t('plusBody')}</p>
        </section>
      )}

      {program ? (
        <section className="mb-6" aria-labelledby="plus-benefits">
          <h2 id="plus-benefits" className="mb-3 text-lg font-bold">
            {t('plusBenefitsTitle')}
          </h2>
          <ul className="grid gap-3 sm:grid-cols-3">
            <Benefit
              icon="truck"
              title={
                program.free_deliveries_per_cycle
                  ? t('plusBenefitFreeTitle', { count: program.free_deliveries_per_cycle })
                  : t('plusBenefitFreeDeliveries')
              }
              body={t('plusBenefitFreeBody')}
            />
            {program.delivery_discount_percent ? (
              <Benefit
                icon="tag"
                title={t('plusBenefitDeliveryTitle', { percent: formatPercent(program.delivery_discount_percent) })}
                body={t('plusBenefitDeliveryBody')}
              />
            ) : null}
            <Benefit icon="store" title={t('plusBenefitStoresTitle')} body={t('plusBenefitStoresBody')} />
          </ul>
        </section>
      ) : null}

      {active ? (
        <div className="mb-6 flex flex-wrap gap-2">
          <button
            type="button"
            className="btn-primary"
            disabled={Boolean(pending)}
            onClick={() => setRequest({ type: 'renew' })}
          >
            {t('plusRenewRequest')}
          </button>
          <button
            type="button"
            className="btn-secondary text-danger"
            disabled={Boolean(pending)}
            onClick={() => setRequest({ type: 'cancel' })}
          >
            {t('plusCancelRequest')}
          </button>
        </div>
      ) : null}

      <section className="mb-6" aria-labelledby="plus-plans">
        <h2 id="plus-plans" className="mb-3 text-lg font-bold">
          {t('plusSubscription')}
        </h2>
        {plans.data.plans.length === 0 ? (
          <EmptyState title={t('plusUnavailableTitle')} body={t('plusUnavailableBody')} />
        ) : (
          <ul className="grid gap-4 md:grid-cols-2">
            {plans.data.plans.map((plan) => (
              <li key={plan.id} className="card flex flex-col gap-3 p-5">
                <div className="flex items-start justify-between gap-2">
                  <h3 className="text-lg font-bold">{plan.name}</h3>
                  {m?.plan?.id === plan.id && active ? <Chip tone="success">{t('plusActiveTitle')}</Chip> : null}
                </div>
                {plan.description ? <p className="text-sm text-muted">{plan.description}</p> : null}
                <dl className="grid grid-cols-2 gap-2 text-sm">
                  {plan.duration_days ? (
                    <div>
                      <dt className="text-muted">{t('plusPlanDuration')}</dt>
                      <dd className="font-semibold">{t('plusDays', { count: plan.duration_days })}</dd>
                    </div>
                  ) : null}
                  <div>
                    <dt className="text-muted">{t('plusFreeDelivery')}</dt>
                    <dd className="font-semibold">
                      {plan.free_deliveries_per_cycle !== null
                        ? t('plusFreeDeliveriesPerCycle', { count: plan.free_deliveries_per_cycle })
                        : t('plusFreeDeliveriesPlanShort')}
                    </dd>
                  </div>
                </dl>
                {plan.display_price ? (
                  <p className="font-bold text-primary">
                    {t('plusPriceOffApp', {
                      price: plan.currency ? `${plan.display_price} ${plan.currency}` : plan.display_price,
                    })}
                  </p>
                ) : null}
                <Discounts list={plan.store_benefits} lang={lang} />
                <div className="mt-auto flex flex-wrap gap-2 pt-2">
                  {!active ? (
                    <button
                      type="button"
                      className="btn-primary"
                      disabled={Boolean(pending)}
                      onClick={() => setRequest({ type: 'new', plan })}
                    >
                      {t('plusSubmitRequest')}
                    </button>
                  ) : m?.plan?.id !== plan.id ? (
                    <button
                      type="button"
                      className="btn-secondary"
                      disabled={Boolean(pending)}
                      onClick={() => setRequest({ type: 'change', plan })}
                    >
                      {t('plusSendRequest')}
                    </button>
                  ) : null}
                </div>
              </li>
            ))}
          </ul>
        )}
        <p className="mt-3 text-sm text-muted">{t('plusApprovalNote')}</p>
        {whatsapp ? (
          <div className="card mt-4 flex flex-col items-start gap-2 p-4 sm:flex-row sm:items-center">
            <p className="flex-1 text-sm text-muted">{t('plusWhatsappNote')}</p>
            <a href={whatsapp} target="_blank" rel="noopener noreferrer" className="btn-secondary">
              {t('plusWhatsappSubscribe')}
            </a>
          </div>
        ) : null}
      </section>

      {eligible.data?.has_active_cycle && eligible.data.discounts.length ? (
        <section className="card mb-6 p-5" aria-labelledby="plus-eligible">
          <h2 id="plus-eligible" className="text-lg font-bold">
            {t('plusDiscountsTitle')}
          </h2>
          <p className="mb-3 text-sm text-muted">{t('plusDiscountsSubtitle')}</p>
          <Discounts list={eligible.data.discounts} lang={lang} />
          <p className="mt-3 text-xs text-muted">{eligible.data.note ?? t('plusDiscountAtCheckout')}</p>
        </section>
      ) : null}

      <section aria-labelledby="plus-req">
        <h2 id="plus-req" className="mb-3 text-lg font-bold">
          {t('plusMyRequests')}
        </h2>
        {requests.data?.length ? (
          <ul className="card divide-y divide-line">
            {requests.data.map((r) => (
              <li key={r.id} className="flex flex-col gap-1 p-4">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <span className="font-semibold">
                    {r.type_label}
                    {r.plan ? ` · ${r.plan.name}` : ''}
                  </span>
                  <Chip tone={r.status === 'approved' ? 'success' : r.status === 'rejected' ? 'danger' : 'gold'}>
                    {r.status_label}
                  </Chip>
                </div>
                <span className="text-sm text-muted">{formatDateTime(r.created_at, lang)}</span>
                {r.note ? <p className="text-sm">{r.note}</p> : null}
                {r.admin_note ? <p className="text-sm text-muted">{r.admin_note}</p> : null}
              </li>
            ))}
          </ul>
        ) : (
          <p className="text-muted">{t('plusNoRequests')}</p>
        )}
      </section>

      {request ? <RequestDialog request={request} onClose={() => setRequest(null)} /> : null}
    </div>
  );
}

function Banner({ tone, title, body }: { tone: 'gold' | 'danger' | 'muted'; title: string; body: string }) {
  const tones = { gold: 'border-gold bg-gold/15', danger: 'border-danger bg-danger/10', muted: 'border-line bg-chip' };
  return (
    <div role="status" className={`mb-5 rounded-card border p-4 ${tones[tone]}`}>
      <p className="font-bold">{title}</p>
      {body ? <p className="text-sm">{body}</p> : null}
    </div>
  );
}

function Benefit({ icon, title, body }: { icon: 'truck' | 'tag' | 'store'; title: string; body: string }) {
  return (
    <li className="card flex gap-3 p-4">
      <Icon name={icon} className="mt-0.5 text-accent" />
      <div>
        <p className="font-semibold">{title}</p>
        <p className="text-sm text-muted">{body}</p>
      </div>
    </li>
  );
}

/** Fixed amounts and caps carry no currency in the API: shown as numbers (handoff 04 §9). */
function Discounts({ list, lang }: { list: StoreDiscount[]; lang: string }) {
  const { t } = useTranslation();
  if (!list.length) return <p className="text-sm text-muted">{t('plusNoDiscounts')}</p>;
  return (
    <ul className="flex flex-col gap-1 text-sm">
      {list.map((d, i) => (
        <li key={i} className="flex flex-wrap justify-between gap-2">
          <span>{localized(d.store.name, lang)}</span>
          <span className="font-semibold text-accent">
            {d.discount_type === 'percent'
              ? t('plusDiscountPercent', { value: formatPercent(d.discount_value) })
              : t('plusDiscountFixed', { amount: percentNumber(d.discount_value) })}
            {d.max_discount ? ` · ${t('plusDiscountUpTo', { amount: percentNumber(d.max_discount) })}` : ''}
            {d.min_order ? ` · ${t('plusDiscountMinOrder', { amount: percentNumber(d.min_order) })}` : ''}
          </span>
        </li>
      ))}
    </ul>
  );
}

function ActiveMembership({ cycle, planName, next }: { cycle: PlusCycle; planName: string; next: PlusCycle | null }) {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const daysLeft = Math.max(0, Math.ceil((new Date(cycle.ends_at).getTime() - Date.now()) / 86_400_000));
  return (
    <section className="mb-5 rounded-dialog bg-hero p-6 text-on-hero" aria-labelledby="plus-active">
      <div className="flex items-center gap-2">
        <Icon name="crown" className="size-7 text-gold" />
        <h2 id="plus-active" className="text-xl font-bold">
          {t('plusActiveTitle')}
        </h2>
      </div>
      <p className="text-on-hero/85">{planName}</p>
      <dl className="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
        <Stat label={t('plusValidUntil')} value={formatDate(cycle.ends_at, lang)} />
        <Stat label={t('plusDaysLeft')} value={t('plusDays', { count: daysLeft })} />
        <Stat
          label={t('plusFreeDeliveriesLeft')}
          value={`${cycle.free_deliveries_remaining} / ${cycle.free_deliveries_total}`}
        />
        {cycle.delivery_discount_percent ? (
          <Stat label={t('plusDeliverySaved')} value={formatPercent(cycle.delivery_discount_percent)} />
        ) : null}
      </dl>
      {cycle.free_deliveries_remaining === 0 ? (
        <p className="mt-3 text-sm text-on-hero/85">
          {cycle.delivery_discount_percent ? t('plusFreeExhausted') : t('plusFreeExhaustedNoDiscount')}
        </p>
      ) : null}
      {next ? (
        <p className="mt-3 text-sm text-on-hero/85">{`${t('plusNextCycle')}: ${formatDate(next.starts_at, lang)}`}</p>
      ) : null}
    </section>
  );
}

function Stat({ label, value }: { label: string; value: string }) {
  return (
    <div className="rounded-chip bg-on-hero/10 p-3">
      <dt className="text-xs text-on-hero/75">{label}</dt>
      <dd className="font-bold" dir="auto">
        {value}
      </dd>
    </div>
  );
}

function RequestDialog({
  request,
  onClose,
}: {
  request: { type: PlusRequestType; plan?: PlusPlan };
  onClose: () => void;
}) {
  const { t } = useTranslation();
  const submit = useSubmitPlusRequest();
  const toast = useToast();
  const errorMessage = useErrorMessage();
  const [note, setNote] = useState('');
  const title =
    request.type === 'cancel'
      ? t('plusCancelQuestion')
      : request.type === 'renew'
        ? t('plusRenewQuestion')
        : t('plusRequestTitle');
  return (
    <ConfirmDialog
      open
      onOpenChange={(open) => !open && onClose()}
      title={title}
      body={t('plusRequestReviewNote')}
      confirmLabel={t('plusSend')}
      danger={request.type === 'cancel'}
      busy={submit.isPending}
      onConfirm={() =>
        submit.mutate(
          {
            type: request.type,
            ...(request.plan ? { plan_id: request.plan.id } : {}),
            ...(note.trim() ? { note: note.trim() } : {}),
          },
          {
            onSuccess: () => {
              toast.show(t('plusRequestSent'));
              onClose();
            },
            onError: (e) => toast.show(errorMessage(e) || t('plusRequestNotPossible'), 'error'),
          },
        )
      }
    >
      {request.plan ? <p className="mb-3 font-semibold">{request.plan.name}</p> : null}
      <TextArea
        label={t('cancelReasonHint')}
        value={note}
        onChange={(e) => setNote(e.target.value)}
        maxLength={500}
        rows={2}
      />
    </ConfirmDialog>
  );
}
