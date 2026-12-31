import type { TFunction } from 'i18next';
import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import type { PlusCycle, PlusMembership, PlusPlan, PlusProgram, PlusRequest, StoreDiscount } from '@/shared/api/types';
import { formatDate, formatDateTime, localized, money, percentNumber } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { ConfirmDialog } from '@/shared/ui/Dialog';
import { WhatsappMark } from '@/shared/ui/WhatsappMark';
import { Icon, type IconName } from '@/shared/ui/Icon';
import { Img, ListSkeleton, PageHeader, useErrorMessage } from '@/shared/ui/kit';
import { ErrorState } from '@/shared/ui/states';
import { useToast } from '@/shared/ui/Toast';
import { useBranches } from '../catalog/api';
import {
  safeWhatsappUrl,
  useEligibleDiscounts,
  usePlusMembership,
  usePlusPlans,
  usePlusRequests,
  useSubmitPlusRequest,
  type PlusRequestType,
} from './api';

type View = 'unavailable' | 'intro' | 'pending' | 'rejected' | 'active' | 'stopped' | 'expired';

/** Plans, membership and requests read together, as the app's PlusOverview. */
function usePlusOverview() {
  const plans = usePlusPlans();
  const membership = usePlusMembership();
  const requests = usePlusRequests();
  const pending = plans.isPending || membership.isPending || requests.isPending;
  const error = plans.error ?? membership.error ?? requests.error;
  if (pending || error || !plans.data || membership.data === undefined || !requests.data) {
    return {
      pending,
      error,
      refetch: () => void Promise.all([plans.refetch(), membership.refetch(), requests.refetch()]),
      data: null,
    };
  }
  const m = membership.data;
  const list = requests.data;
  const latest = list[0] ?? null;
  const view: View =
    m?.status === 'active'
      ? 'active'
      : latest?.status === 'pending'
        ? 'pending'
        : latest?.status === 'rejected'
          ? 'rejected'
          : m?.status === 'cancelled'
            ? 'stopped'
            : m?.status === 'ended'
              ? 'expired'
              : plans.data.plans.length
                ? 'intro'
                : 'unavailable';
  const plan = plans.data.plans.find((p) => p.id === m?.plan?.id) ?? plans.data.plans[0] ?? null;
  return {
    pending: false,
    error: null,
    refetch: () => void Promise.all([plans.refetch(), membership.refetch(), requests.refetch()]),
    data: {
      view,
      plan,
      plans: plans.data.plans,
      program: plans.data.program,
      membership: m,
      requests: list,
      latest,
      pendingRequest: list.find((r) => r.status === 'pending') ?? null,
    },
  };
}

/** The app's isSubscribedAt: active, and the current cycle has not ended (or a next one is approved). */
function subscribedAt(m: PlusMembership | null, now: number): boolean {
  if (!m || m.status !== 'active') return false;
  return (m.current_cycle ? new Date(m.current_cycle.ends_at).getTime() > now : false) || m.next_cycle !== null;
}

const positivePercent = (v: string | number | null | undefined) => {
  const p = percentNumber(v);
  return p && p !== '0' ? p : null;
};
const ltrPercent = (p: string) => `⁦${p}%⁩`;

/** The PLUS pages' header: "WAFFRLI PLUS" over the promise, with a back key. */
function PlusHeader({ title, eyebrow }: { title?: string; eyebrow?: string }) {
  const { t } = useTranslation();
  return <PageHeader title={title ?? t('plusScreenTitle')} eyebrow={eyebrow ?? t('plusScreenSubtitle')} back />;
}

/** Pinned bottom action area (the app's _BottomActions). */
function BottomActions({ children }: { children: ReactNode }) {
  return (
    <div className="sticky bottom-[calc(4rem+env(safe-area-inset-bottom))] z-30 -mx-4 mt-4 border-t border-line bg-bg px-4 py-3 lg:bottom-0">
      {children}
    </div>
  );
}

function SectionTitle({ children }: { children: ReactNode }) {
  return (
    <h2 className="mb-2 flex items-center gap-2 text-[17px] font-bold">
      <span className="h-4 w-1 rounded-full bg-gold" />
      {children}
    </h2>
  );
}

function NoteCard({ text, warning = false }: { text: string; warning?: boolean }) {
  return (
    <p
      className={`mt-3 flex items-start gap-2 rounded-chip p-3 text-sm ${warning ? 'bg-[#c2413b]/10 text-[#a3324a] dark:text-[#f2b8b5]' : 'bg-chip text-ink'}`}
    >
      <Icon name="info" className="mt-0.5 size-4 shrink-0" />
      {text}
    </p>
  );
}

/**
 * F31, as the app's PLUS page (2026-12-11 premium edition): a deep-emerald membership card with a
 * gold rim, notes, the subscription facts as tiles, the benefits (stores open the discounts), the
 * WhatsApp action and the text actions. Everything shown is the server's.
 */
export function PlusPage() {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const navigate = useNavigate();
  const overview = usePlusOverview();
  const errorMessage = useErrorMessage();
  const [confirm, setConfirm] = useState<{ type: PlusRequestType; question: string } | null>(null);
  if (overview.pending) return <ListSkeleton rows={3} className="h-40" />;
  if (overview.error || !overview.data)
    return <ErrorState message={errorMessage(overview.error)} onRetry={overview.refetch} />;
  const o = overview.data;
  const now = Date.now();
  const lapsed = o.view === 'active' && !subscribedAt(o.membership, now);
  const offer = lapsed || o.view === 'expired';
  const shown: View = !offer ? o.view : o.plan ? 'intro' : 'unavailable';
  const running = o.view === 'active' && !lapsed;
  const liveCycle = running ? (o.membership?.current_cycle ?? null) : null;
  const planName = shown === 'intro' ? o.plan?.name : (o.membership?.plan?.name ?? o.plan?.name);
  const headline = {
    unavailable: t('plusUnavailableTitle'),
    intro: t('plusIntroTitle'),
    pending: t('plusPendingTitle'),
    rejected: t('plusRejectedTitle'),
    active: t('plusActiveTitle'),
    stopped: t('plusStoppedTitle'),
    expired: t('plusExpiredTitle'),
  }[shown];
  const deliveryPercent = positivePercent(
    liveCycle?.delivery_discount_percent ?? o.plan?.delivery_discount_percent ?? o.program?.delivery_discount_percent,
  );
  const free = liveCycle?.free_deliveries_total ?? o.plan?.free_deliveries_per_cycle ?? 0;
  const price = o.plan
    ? o.plan.display_price
      ? o.plan.currency
        ? money(o.plan.display_price, o.plan.currency, lang)
        : o.plan.display_price
      : t('plusByAdminApproval')
    : null;
  const duration = o.plan?.duration_days ? t('plusDays', { count: o.plan.duration_days }) : null;
  const facts: Fact[] = liveCycle
    ? [
        {
          icon: 'truck',
          label: t('plusFreeDeliveriesLeft'),
          value: `⁦${liveCycle.free_deliveries_remaining} / ${liveCycle.free_deliveries_total}⁩`,
          tone: 'emerald',
        },
        ...(duration
          ? [{ icon: 'calendar', label: t('plusPlanDuration'), value: duration, tone: 'emerald' } as Fact]
          : []),
        ...(o.membership?.next_cycle
          ? [
              {
                icon: 'refresh',
                label: t('plusNextCycle'),
                value: formatDate(o.membership.next_cycle.starts_at, lang),
                tone: 'gold',
              } as Fact,
            ]
          : []),
        ...(price
          ? [
              {
                icon: 'tag',
                label: t('plusSubscription'),
                value: price,
                tone: 'gold',
                wide: true,
                highlight: true,
              } as Fact,
            ]
          : []),
      ]
    : o.plan
      ? [
          { icon: 'tag', label: t('plusSubscription'), value: price ?? '', tone: 'gold', wide: true, highlight: true },
          ...(duration
            ? [{ icon: 'calendar', label: t('plusPlanDuration'), value: duration, tone: 'emerald' } as Fact]
            : []),
          {
            icon: 'truck',
            label: t('plusFreeDelivery'),
            value: t('plusDeliveriesCount', { count: o.plan.free_deliveries_per_cycle ?? 0 }),
            tone: 'emerald',
          },
        ]
      : [{ icon: 'info', label: t('plusSubscription'), value: t('plusUnavailableBody'), tone: 'muted', wide: true }];
  const exhausted = liveCycle && liveCycle.free_deliveries_remaining === 0 && liveCycle.free_deliveries_total > 0;

  return (
    <div className="mx-auto max-w-2xl">
      <PlusHeader />
      <div className="relative -mt-10">
        <MembershipCard view={shown} headline={headline} planName={planName ?? null} cycle={liveCycle} />
        {o.view === 'rejected' && o.latest?.admin_note ? <NoteCard text={o.latest.admin_note} warning /> : null}
        {o.view === 'active' && o.pendingRequest ? (
          <NoteCard text={t('plusPendingRequestNote', { type: o.pendingRequest.type_label })} />
        ) : null}
        {exhausted ? (
          <NoteCard
            text={
              deliveryPercent
                ? t('plusFreeExhausted', { percent: ltrPercent(deliveryPercent) })
                : t('plusFreeExhaustedNoDiscount')
            }
          />
        ) : null}

        <div className="mt-5">
          <SectionTitle>{t('plusDetailsTitle')}</SectionTitle>
          <div className="grid grid-cols-1 gap-2 min-[360px]:grid-cols-2">
            {facts.map((f, i) => (
              <FactTile key={i} fact={f} wide={Boolean(f.wide) || (i === facts.length - 1 && facts.length % 2 === 1)} />
            ))}
          </div>
        </div>

        {shown !== 'unavailable' ? (
          <div className="mt-5">
            <SectionTitle>{t('plusBenefitsTitle')}</SectionTitle>
            <ul className="divide-y divide-line overflow-hidden rounded-card border border-line bg-surface">
              {free > 0 ? <BenefitRow icon="truck" title={t('plusBenefitFreeShort')} badge={`⁦${free}⁩`} /> : null}
              {deliveryPercent ? (
                <BenefitRow
                  icon="tag"
                  title={t('plusBenefitDeliveryShort')}
                  body={t('plusBenefitDeliveryAfterFree')}
                  badge={ltrPercent(deliveryPercent)}
                />
              ) : null}
              <BenefitRow icon="store" gold title={t('plusBenefitStoresTitle')} to="/plus/discounts" />
            </ul>
          </div>
        ) : null}

        {shown !== 'unavailable' && shown !== 'active' ? (
          <WhatsappButton program={o.program} contactOnly={o.view === 'pending'} />
        ) : null}

        <div className="mt-2 grid grid-cols-2">
          {o.view !== 'pending' ? (
            <Link to="/plus/requests" className="btn-ghost justify-center text-muted">
              {t('plusMyRequests')}
            </Link>
          ) : null}
          {running ? (
            <button
              type="button"
              className="btn-ghost justify-center text-[#c2413b]"
              disabled={Boolean(o.pendingRequest)}
              onClick={() => setConfirm({ type: 'cancel', question: t('plusCancelQuestion') })}
            >
              {t('plusCancelMine')}
            </button>
          ) : null}
        </div>

        {lapsed ? (
          <BottomActions>
            <button
              type="button"
              className="btn-primary w-full"
              disabled={Boolean(o.pendingRequest)}
              onClick={() => setConfirm({ type: 'renew', question: t('plusRenewQuestion') })}
            >
              {t('plusSubmitRequest')}
            </button>
          </BottomActions>
        ) : !running && ['intro', 'rejected', 'stopped', 'expired'].includes(o.view) ? (
          <BottomActions>
            <button type="button" className="btn-primary w-full" onClick={() => void navigate('/plus/request')}>
              {t('plusSubmitRequest')}
            </button>
          </BottomActions>
        ) : o.view === 'pending' ? (
          <BottomActions>
            <button type="button" className="btn-primary w-full" onClick={() => void navigate('/plus/requests')}>
              {t('plusFollowRequest')}
            </button>
          </BottomActions>
        ) : null}
      </div>
      {confirm ? (
        <SendConfirm type={confirm.type} question={confirm.question} onClose={() => setConfirm(null)} />
      ) : null}
    </div>
  );
}

function SendConfirm({
  type,
  question,
  planId,
  onClose,
  onSent,
}: {
  type: PlusRequestType;
  question: string;
  planId?: number;
  onClose: () => void;
  onSent?: () => void;
}) {
  const { t } = useTranslation();
  const submit = useSubmitPlusRequest();
  const toast = useToast();
  const errorMessage = useErrorMessage();
  return (
    <ConfirmDialog
      open
      onOpenChange={(open) => !open && onClose()}
      title={question}
      body={t('plusRequestReviewNote')}
      confirmLabel={t('plusSend')}
      danger={type === 'cancel'}
      busy={submit.isPending}
      onConfirm={() =>
        submit.mutate(
          { type, ...(planId ? { plan_id: planId } : {}) },
          {
            onSuccess: () => {
              toast.show(t('plusRequestSent'));
              onClose();
              onSent?.();
            },
            onError: (e) => toast.show(errorMessage(e) || t('plusRequestNotPossible'), 'error'),
          },
        )
      }
    />
  );
}

/** The membership card: gold-rimmed deep emerald, crown medallion, wordmark, status pill, title, cycle. */
function MembershipCard({
  view,
  headline,
  planName,
  cycle,
}: {
  view: View;
  headline: string;
  planName: string | null;
  cycle: PlusCycle | null;
}) {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const status = {
    active: [t('plusStatusActive'), 'bg-[#3ccb7f]/20 text-[#9fe7bf]'],
    expired: [t('plusStatusEnded'), 'bg-[#e5484d]/20 text-[#f5b5b7]'],
    pending: [t('plusStatusPending'), 'bg-gold/20 text-[#f3dca0]'],
    rejected: [t('plusStatusRejected'), 'bg-[#e5484d]/20 text-[#f5b5b7]'],
    stopped: [t('plusStatusStopped'), 'bg-white/10 text-white/80'],
    intro: [t('plusStatusNone'), 'bg-white/10 text-white/80'],
    unavailable: [t('plusStatusUnavailable'), 'bg-white/10 text-white/80'],
  }[view];
  const informative = ['intro', 'pending', 'rejected', 'unavailable'].includes(view);
  let progress: ReactNode = null;
  if (cycle) {
    const start = new Date(cycle.starts_at).getTime();
    const end = new Date(cycle.ends_at).getTime();
    const total = Math.max(1, Math.round((end - start) / 86_400_000));
    const left = Math.max(0, Math.min(total, Math.ceil((end - Date.now()) / 86_400_000)));
    progress = (
      <div className="mt-4">
        <div className="flex items-baseline justify-between text-sm">
          <span className="text-white/80">{t('plusDaysLeft')}</span>
          <span className="font-bold text-[#f3dca0]">{t('plusDaysOf', { value: `⁦${left} / ${total}⁩` })}</span>
        </div>
        <div className="mt-1.5 h-1.5 overflow-hidden rounded-full bg-white/15">
          <div
            className="h-full rounded-full bg-gradient-to-r from-[#e3cb8e] to-[#c9a35a]"
            style={{ width: `${(left / total) * 100}%` }}
          />
        </div>
        <p className="mt-1.5 text-xs text-white/75">
          {t('plusValidUntil')} {formatDate(cycle.ends_at, lang)}
        </p>
      </div>
    );
  }
  return (
    <section className="relative overflow-hidden rounded-[22px] border-[1.3px] border-[#e3cb8e]/85 bg-gradient-to-br from-[#0f4a39] to-[#083528] p-[18px] text-white shadow-[0_10px_16px_-4px_rgba(201,163,90,0.22)]">
      <svg
        aria-hidden="true"
        className="pointer-events-none absolute -top-10 -end-10 size-40 text-gold"
        viewBox="0 0 100 100"
        fill="none"
      >
        <circle cx="70" cy="30" r="38" stroke="currentColor" strokeOpacity="0.25" />
        <circle cx="70" cy="30" r="28" stroke="currentColor" strokeOpacity="0.18" />
      </svg>
      <div className="flex items-center gap-3">
        <span className="flex size-[42px] items-center justify-center rounded-full border border-gold/55 bg-gold/12 text-gold">
          <Icon name="crown" className="size-[22px]" />
        </span>
        <span dir="ltr" className="text-base font-extrabold tracking-[0.12em] text-gold">
          WAFFRLI PLUS
        </span>
      </div>
      <span className={`mt-4 inline-block rounded-full px-2.5 py-0.5 text-xs font-bold ${status[1]}`}>{status[0]}</span>
      <h2 className="mt-2 text-lg font-bold">{planName ?? headline}</h2>
      {planName && informative ? <p className="text-white/90">{headline}</p> : null}
      {progress}
    </section>
  );
}

interface Fact {
  icon: IconName;
  label: string;
  value: string;
  tone: 'emerald' | 'gold' | 'muted';
  wide?: boolean;
  highlight?: boolean;
  note?: string;
}

function FactTile({ fact, wide }: { fact: Fact; wide: boolean }) {
  const tone =
    fact.tone === 'gold' ? 'text-[#9a7424] dark:text-gold' : fact.tone === 'emerald' ? 'text-accent' : 'text-muted';
  return (
    <div
      className={`card flex items-center gap-3 rounded-card p-3 ${wide ? 'min-[360px]:col-span-2' : ''} ${fact.highlight ? 'border-gold/60' : ''}`}
    >
      <Icon name={fact.icon} className={`size-6 shrink-0 ${tone}`} />
      <div className="min-w-0">
        <p className="text-xs text-muted">{fact.label}</p>
        <p className={`font-bold ${fact.highlight ? 'text-lg' : ''}`}>{fact.value}</p>
        {fact.note ? <p className="text-[11px] text-muted">{fact.note}</p> : null}
      </div>
    </div>
  );
}

function BenefitRow({
  icon,
  title,
  body,
  badge,
  to,
  gold = false,
}: {
  icon: IconName;
  title: string;
  body?: string;
  badge?: string;
  to?: string;
  gold?: boolean;
}) {
  const content = (
    <>
      <Icon name={icon} className={`size-6 shrink-0 ${gold ? 'text-[#9a7424] dark:text-gold' : 'text-accent'}`} />
      <span className="min-w-0 flex-1">
        <span className="block font-semibold">{title}</span>
        {body ? <span className="block text-[13px] text-muted">{body}</span> : null}
      </span>
      {badge ? <span className="rounded-full bg-chip px-2.5 py-0.5 text-sm font-bold text-accent">{badge}</span> : null}
      {to ? <Icon name="chevron" className="size-5 text-muted" /> : null}
    </>
  );
  return (
    <li>
      {to ? (
        <Link to={to} className="flex items-center gap-3 px-4 py-3 hover:bg-chip">
          {content}
        </Link>
      ) : (
        <div className="flex items-center gap-3 px-4 py-3">{content}</div>
      )}
    </li>
  );
}

/** Subscribe (or contact while pending) on WhatsApp with the admins' ready message; activates nothing. */
function WhatsappButton({ program, contactOnly }: { program: PlusProgram | null; contactOnly: boolean }) {
  const { t } = useTranslation();
  const url = safeWhatsappUrl(program?.subscription?.whatsapp_url);
  if (!url) return <p className="mt-4 text-center text-sm text-muted">{t('plusWhatsappUnavailable')}</p>;
  return (
    <a
      href={url}
      target="_blank"
      rel="noopener noreferrer"
      className="mt-4 flex min-h-[46px] items-center justify-center gap-2 rounded-button border border-accent/40 bg-accent/5 font-semibold text-accent"
    >
      <WhatsappMark className="size-5" />
      {contactOnly ? t('plusWhatsappContact') : t('plusWhatsappSubscribe')}
    </a>
  );
}

function CheckTile({ text, muted = false }: { text: string; muted?: boolean }) {
  return (
    <li
      className={`flex items-start gap-2 rounded-[20px] bg-surface p-3 text-sm ${muted ? 'text-muted' : 'font-semibold'}`}
    >
      <Icon name="check" className="mt-0.5 size-5 shrink-0 text-accent" />
      {text}
    </li>
  );
}

/** Submit a PLUS request: the plan's terms and "send" (the app's plusRequest). */
export function PlusRequestPage() {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const navigate = useNavigate();
  const overview = usePlusOverview();
  const errorMessage = useErrorMessage();
  const [planId, setPlanId] = useState<number | null>(null);
  const [confirm, setConfirm] = useState(false);
  if (overview.pending) return <ListSkeleton rows={3} className="h-28" />;
  if (overview.error || !overview.data)
    return <ErrorState message={errorMessage(overview.error)} onRetry={overview.refetch} />;
  const o = overview.data;
  const selected = o.plans.find((p) => p.id === planId) ?? o.plan ?? o.plans[0] ?? null;
  const active = o.membership?.status === 'active';
  const allowed = Boolean(selected && !active && !o.requests.some((r) => r.status === 'pending' && r.type === 'new'));
  const price = (p: PlusPlan) =>
    p.display_price ? (p.currency ? money(p.display_price, p.currency, lang) : p.display_price) : null;
  return (
    <div className="mx-auto max-w-2xl">
      <PlusHeader title={t('plusRequestTitle')} eyebrow={t('plusRequestReviewNote')} />
      <div className="relative -mt-10">
        {!selected ? (
          <p className="card rounded-[20px] p-6 text-center">{t('plusUnavailableBody')}</p>
        ) : (
          <>
            {o.plans.length > 1 ? (
              <div className="mb-3 flex flex-col gap-2">
                {o.plans.map((p) => (
                  <button
                    key={p.id}
                    type="button"
                    aria-pressed={p.id === selected.id}
                    onClick={() => setPlanId(p.id)}
                    className={`card flex items-center gap-2 rounded-[20px] p-4 text-start ${p.id === selected.id ? 'border-accent ring-1 ring-accent' : ''}`}
                  >
                    <span className="flex-1 font-semibold">{p.name}</span>
                    {price(p) ? <span>{price(p)}</span> : null}
                  </button>
                ))}
              </div>
            ) : null}
            <PlanBenefits plan={selected} price={price(selected)} />
            {!allowed ? (
              <NoteCard
                text={
                  o.pendingRequest
                    ? t('plusPendingRequestNote', { type: o.pendingRequest.type_label })
                    : t('plusRequestNotPossible')
                }
              />
            ) : null}
          </>
        )}
        <BottomActions>
          <button type="button" className="btn-primary w-full" disabled={!allowed} onClick={() => setConfirm(true)}>
            {t('plusSendRequest')}
          </button>
        </BottomActions>
      </div>
      {confirm && selected ? (
        <SendConfirm
          type="new"
          planId={selected.id}
          question={t('plusRequestTitle')}
          onClose={() => setConfirm(false)}
          onSent={() => void navigate('/plus')}
        />
      ) : null}
    </div>
  );
}

/** What the plan gives, as the app's review tiles: deliveries, duration, delivery discount and stores. */
function PlanBenefits({ plan, price }: { plan: PlusPlan; price: string | null }) {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const free = plan.free_deliveries_per_cycle ?? 0;
  const delivery = Number(plan.delivery_discount_percent ?? 0) > 0 ? plan.delivery_discount_percent : null;
  const stores = (plan.store_benefits ?? []).filter((d) => d.store.id > 0);
  const facts: Fact[] = [];
  if (plan.duration_days)
    facts.push({
      icon: 'calendar',
      label: t('plusPlanDuration'),
      value: t('plusDays', { count: plan.duration_days }),
      tone: 'emerald',
    });
  if (delivery)
    facts.push({
      icon: 'tag',
      label: t('plusBenefitDeliveryShort'),
      value: ltrPercent(percentNumber(delivery)),
      tone: 'gold',
      note: t('plusBenefitDeliveryAfterFree'),
    });
  return (
    <div className="grid grid-cols-2 gap-2">
      <div className="card flex flex-col justify-between gap-3 rounded-[20px] bg-accent/10 p-4">
        <Icon name="truck" className="size-6 text-accent" />
        <div>
          <p className={`font-extrabold text-accent ${free > 0 ? 'text-[42px] leading-none' : 'text-lg'}`}>
            {free > 0 ? free : t('plusDeliveriesCount', { count: free })}
          </p>
          <p className="mt-1 font-bold">{t('plusBenefitFreeShort')}</p>
        </div>
      </div>
      <div className="flex flex-col gap-2 *:flex-1">
        {facts.map((f) => (
          <FactTile key={f.label} fact={f} wide={false} />
        ))}
      </div>
      <div className="card col-span-2 rounded-[18px] p-3.5">
        <p className="flex items-center gap-2 font-bold">
          <Icon name="store" className="size-5 text-[#9a7424] dark:text-gold" />
          {t('plusBenefitStoresTitle')}
        </p>
        {stores.length ? (
          <ul className="mt-2 divide-y divide-line border-t border-line">
            {stores.slice(0, 3).map((d) => (
              <li key={d.store.id} className="flex items-center gap-2 py-2 text-sm">
                <span className="min-w-0 flex-1 truncate font-semibold">{localized(d.store.name, lang)}</span>
                <span className="shrink-0 font-bold text-accent">{discountText(d, t)}</span>
              </li>
            ))}
            {stores.length > 3 ? <li className="pt-2 text-[13px] text-muted">{t('plusAndMore')}</li> : null}
          </ul>
        ) : null}
      </div>
      {price ? <p className="col-span-2 text-[13px] text-muted">{t('plusPriceOffApp', { price })}</p> : null}
    </div>
  );
}

/** "10% off · up to … · min. order …" (fixed amounts and caps carry no currency in the API). */
function discountText(d: StoreDiscount, t: TFunction): string {
  return [
    d.discount_type === 'percent'
      ? t('plusDiscountPercent', { value: ltrPercent(percentNumber(d.discount_value)) })
      : t('plusDiscountFixed', { amount: percentNumber(d.discount_value) }),
    d.max_discount ? t('plusDiscountUpTo', { amount: percentNumber(d.max_discount) }) : null,
    d.min_order ? t('plusDiscountMinOrder', { amount: percentNumber(d.min_order) }) : null,
  ]
    .filter(Boolean)
    .join(t('listSeparator'));
}

/** Every participating store with its PLUS discount (the app's plusDiscounts). */
export function PlusDiscountsPage() {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const navigate = useNavigate();
  const overview = usePlusOverview();
  const eligible = useEligibleDiscounts();
  const branches = useBranches({ perPage: 50 });
  const errorMessage = useErrorMessage();
  if (overview.pending) return <ListSkeleton rows={4} className="h-20" />;
  if (overview.error || !overview.data)
    return <ErrorState message={errorMessage(overview.error)} onRetry={overview.refetch} />;
  const o = overview.data;
  const cycle = subscribedAt(o.membership, Date.now()) ? (o.membership?.current_cycle ?? null) : null;
  // The app's participatingDiscounts: the plan's rules, overridden by the running cycle's snapshot.
  const byStore = new Map<number, StoreDiscount>();
  for (const d of o.plan?.store_benefits ?? []) if (d.store.id > 0) byStore.set(d.store.id, d);
  for (const d of cycle?.store_discounts ?? []) if (d.store.id > 0) byStore.set(d.store.id, d);
  const list = [...byStore.values()];
  const allBranches = branches.data?.pages.flatMap((p) => p.branches) ?? [];
  const best = (storeId: number) =>
    allBranches
      .filter((b) => b.store.id === storeId)
      .sort(
        (a, b) =>
          Number(b.is_accepting_orders) * 2 +
          Number(b.is_open_now) -
          (Number(a.is_accepting_orders) * 2 + Number(a.is_open_now)),
      )[0];
  return (
    <div className="mx-auto max-w-2xl">
      <PlusHeader title={t('plusDiscountsTitle')} eyebrow={t('plusDiscountsSubtitle')} />
      <div className="relative -mt-10">
        {list.length === 0 ? (
          <ul className="rounded-[24px] bg-chip p-3">
            <CheckTile text={t('plusNoDiscounts')} muted />
          </ul>
        ) : (
          <ul className="flex flex-col gap-2">
            {list.map((d) => {
              const branch = best(d.store.id);
              const name = localized(d.store.name, lang);
              const line =
                d.discount_type === 'percent' && !d.max_discount && !d.min_order
                  ? t('plusStoreDiscountLine', { percent: ltrPercent(percentNumber(d.discount_value)) })
                  : `${t('plusStoreDiscountLabel')}${t('listSeparator')}${discountText(d, t)}`;
              const body = (
                <>
                  <Img src={branch?.store.logo_url} alt="" icon="store" className="size-12 shrink-0 rounded-[12px]" />
                  <span className="min-w-0 flex-1">
                    <span className="block truncate font-bold">{name}</span>
                    <span className="flex items-center gap-1 text-[13px] font-semibold text-[#9a7424] dark:text-gold">
                      <Icon name="crown" className="size-3.5" />
                      {line}
                    </span>
                    {!branch ? <span className="block text-xs text-muted">{t('plusStoreNotInArea')}</span> : null}
                  </span>
                  {branch ? <Icon name="chevron" className="size-5 text-muted" /> : null}
                </>
              );
              return (
                <li key={d.store.id}>
                  {branch ? (
                    <Link to={`/stores/${branch.id}`} className="card flex items-center gap-3 rounded-card p-3">
                      {body}
                    </Link>
                  ) : (
                    <div className="card flex items-center gap-3 rounded-card p-3 opacity-80">{body}</div>
                  )}
                </li>
              );
            })}
          </ul>
        )}
        <p className="mt-3 text-[13px] text-muted">{eligible.data?.note ?? t('plusDiscountAtCheckout')}</p>
        <BottomActions>
          <button type="button" className="btn-primary w-full" onClick={() => void navigate('/plus')}>
            {t('plusShowMembership')}
          </button>
        </BottomActions>
      </div>
    </div>
  );
}

/** The PLUS benefits checklist (the app's plusBenefits). */
export function PlusBenefitsPage() {
  const { t } = useTranslation();
  const navigate = useNavigate();
  const overview = usePlusOverview();
  const canSubscribe = overview.data
    ? overview.data.view !== 'active' && overview.data.view !== 'pending' && overview.data.view !== 'unavailable'
    : false;
  return (
    <div className="mx-auto max-w-2xl">
      <PlusHeader title={t('plusBenefitsTitle')} eyebrow={t('plusBenefitsSubtitle')} />
      <ul className="relative -mt-10 flex flex-col gap-2 rounded-[24px] bg-chip p-3">
        <CheckTile text={t('plusBenefitFreeDeliveries')} />
        <CheckTile text={t('plusBenefitDiscounts')} />
        <CheckTile text={t('plusBenefitDashboard')} />
      </ul>
      <BottomActions>
        <button
          type="button"
          className="btn-primary w-full"
          disabled={!canSubscribe}
          onClick={() => void navigate('/plus/request')}
        >
          {t('plusSubscribeNow')}
        </button>
      </BottomActions>
    </div>
  );
}

/** Request history (the app's plusRequests). */
export function PlusRequestsPage() {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const requests = usePlusRequests();
  const errorMessage = useErrorMessage();
  return (
    <div className="mx-auto max-w-2xl">
      <PlusHeader title={t('plusMyRequests')} eyebrow={t('plusRequestReviewNote')} />
      <div className="relative -mt-10">
        {requests.isPending ? (
          <ListSkeleton rows={3} className="h-24" />
        ) : requests.isError ? (
          <ErrorState message={errorMessage(requests.error)} onRetry={() => void requests.refetch()} />
        ) : !requests.data.length ? (
          <NoteCard text={t('plusNoRequests')} />
        ) : (
          <ul className="flex flex-col gap-3">
            {requests.data.map((r: PlusRequest) => (
              <li key={r.id} className="card rounded-[20px] p-4">
                <div className="flex items-center gap-2">
                  <span className="flex-1 text-sm font-semibold">{r.type_label}</span>
                  <span
                    className={`text-[13px] font-bold ${r.status === 'pending' ? 'text-[#9a7424] dark:text-gold' : r.status === 'rejected' ? 'text-danger' : 'text-accent'}`}
                  >
                    {r.status_label}
                  </span>
                </div>
                {r.plan ? <p>{r.plan.name}</p> : null}
                <p className="text-[13px] text-muted">{formatDateTime(r.created_at, lang)}</p>
                {r.admin_note ? <p className="mt-1 text-[13px]">{r.admin_note}</p> : null}
              </li>
            ))}
          </ul>
        )}
      </div>
    </div>
  );
}
