import type { UseInfiniteQueryResult } from '@tanstack/react-query';
import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import type { Pagination } from '@/shared/api/types';
import { formatDateTime, localized, ltr, money } from '@/shared/format/format';
import { currentLanguage } from '@/shared/i18n';
import { Chip, EmptyState, ListSkeleton, LoadMore, PageHeader, QueryView, useErrorMessage } from '@/shared/ui/kit';
import { ErrorState } from '@/shared/ui/states';
import { useCurrencies } from '../account/api';
import { usePayments, useRefunds, useWalletTransactions, useWallets } from './api';

type Tab = 'transactions' | 'payments' | 'refunds';

/** F34/F35: balances (refund-funded only), activity, payments and refunds. No top-up exists. */
export function WalletPage() {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const wallets = useWallets();
  const currencies = useCurrencies();
  const [tab, setTab] = useState<Tab>('transactions');
  const tabs: { id: Tab; label: string }[] = [
    { id: 'transactions', label: t('walletTabTransactions') },
    { id: 'payments', label: t('walletTabPayments') },
    { id: 'refunds', label: t('walletTabRefunds') },
  ];
  const rates = (currencies.data ?? []).filter((c) => !c.is_default && c.exchange_rate);

  return (
    <div className="mx-auto max-w-3xl">
      <PageHeader title={t('walletTitle')} eyebrow={t('walletSubtitle')} back="/account" />
      <QueryView query={wallets} loading={<ListSkeleton rows={1} className="h-28" />}>
        {(list) => (
          <section className="mb-5 grid gap-3 sm:grid-cols-2" aria-label={t('walletBalanceLabel')}>
            {list.length ? (
              list.map((w) => (
                <div
                  key={w.currency}
                  className="rounded-[22px] border border-[#e3cb8e]/80 bg-gradient-to-br from-[#0f4a39] to-[#083528] p-5 text-white"
                >
                  <p className="text-sm font-semibold text-gold">{t('walletBalanceLabel')}</p>
                  <p className="mt-1 text-2xl font-bold">
                    {money(w.balance, w.currency, lang, { code: w.currency, symbol: w.symbol })}
                  </p>
                  <p className="mt-2 text-xs text-gold">{t('walletUseAtCheckout')}</p>
                </div>
              ))
            ) : (
              <div className="card p-5 text-muted">{t('walletEmptyBody')}</div>
            )}
          </section>
        )}
      </QueryView>
      <p className="mb-5 text-sm text-muted">{t('walletFundingNote')}</p>

      <div
        role="tablist"
        aria-label={t('walletTitle')}
        className="mb-4 grid grid-cols-3 gap-1 rounded-button bg-chip p-1"
      >
        {tabs.map((item) => (
          <button
            key={item.id}
            role="tab"
            type="button"
            id={`wtab-${item.id}`}
            aria-selected={tab === item.id}
            aria-controls="wallet-panel"
            onClick={() => setTab(item.id)}
            className={`min-h-11 rounded-chip px-2 text-sm font-semibold ${tab === item.id ? 'bg-surface text-primary shadow-sm' : 'text-muted'}`}
          >
            {item.label}
          </button>
        ))}
      </div>
      <div id="wallet-panel" role="tabpanel" aria-labelledby={`wtab-${tab}`}>
        {tab === 'transactions' ? <Transactions /> : tab === 'payments' ? <Payments /> : <Refunds />}
      </div>

      {rates.length ? (
        <section className="card mt-6 p-4" aria-labelledby="rates">
          <h2 id="rates" className="mb-2 font-bold">
            {t('walletRatesTitle')}
          </h2>
          <ul className="flex flex-col gap-1 text-sm">
            {rates.map((c) => (
              <li key={c.id} className="flex justify-between">
                <span>{`${c.name} (${c.code})`}</span>
                <span dir="ltr" className="font-semibold">
                  {c.exchange_rate}
                </span>
              </li>
            ))}
          </ul>
        </section>
      ) : null}
    </div>
  );
}

function Paged<T>({
  query,
  empty,
  render,
}: {
  query: UseInfiniteQueryResult<{ pages: { items: T[]; pagination: Pagination }[] }>;
  empty: string;
  render: (item: T) => ReactNode;
}) {
  const { t } = useTranslation();
  const errorMessage = useErrorMessage();
  if (query.isPending) return <ListSkeleton rows={3} className="h-16" />;
  if (query.isError) return <ErrorState message={errorMessage(query.error)} onRetry={() => void query.refetch()} />;
  const items = query.data.pages.flatMap((p) => p.items);
  if (!items.length) return <EmptyState title={empty} body={t('walletEmptyBody')} />;
  return (
    <>
      <ul className="card divide-y divide-line">{items.map(render)}</ul>
      <LoadMore query={query as unknown as UseInfiniteQueryResult<unknown>} />
    </>
  );
}

function Transactions() {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const query = useWalletTransactions();
  return (
    <Paged
      query={query}
      empty={t('walletEmptyTransactions')}
      render={(tx) => (
        <li key={tx.id} className="flex items-center gap-3 p-4">
          <div className="min-w-0 flex-1">
            <p className="font-semibold">{tx.type_label}</p>
            <p className="text-sm text-muted">
              {[
                tx.order_number ? t('walletOrderRef', { order: ltr(tx.order_number) }) : null,
                formatDateTime(tx.created_at, lang),
              ]
                .filter(Boolean)
                .join(' · ')}
            </p>
          </div>
          <div className="text-end">
            <p className={`font-bold ${tx.direction === 'credit' ? 'text-accent' : 'text-danger'}`}>
              {tx.direction === 'credit' ? '+' : '−'} {money(tx.amount, tx.currency, lang)}
            </p>
            <p className="text-xs text-muted">
              {t('walletBalanceAfter')}: {money(tx.balance_after, tx.currency, lang)}
            </p>
          </div>
        </li>
      )}
    />
  );
}

function Payments() {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const query = usePayments();
  return (
    <Paged
      query={query}
      empty={t('walletEmptyPayments')}
      render={(p) => (
        <li key={`${p.order_number}-${p.method}-${p.paid_at ?? ''}`} className="flex items-center gap-3 p-4">
          <div className="min-w-0 flex-1">
            <p className="font-semibold">{localized(p.method_label, lang)}</p>
            <p className="text-sm text-muted">
              {[t('walletOrderRef', { order: ltr(p.order_number) }), p.paid_at ? formatDateTime(p.paid_at, lang) : null]
                .filter(Boolean)
                .join(' · ')}
            </p>
          </div>
          <div className="flex flex-col items-end gap-1">
            <span className="font-bold">{money(p.amount, p.currency, lang)}</span>
            <Chip>{p.status_label}</Chip>
          </div>
        </li>
      )}
    />
  );
}

function Refunds() {
  const { t } = useTranslation();
  const lang = currentLanguage();
  const query = useRefunds();
  return (
    <Paged
      query={query}
      empty={t('walletEmptyRefunds')}
      render={(r) => (
        <li key={`${r.order_number}-${r.created_at}`} className="flex items-center gap-3 p-4">
          <div className="min-w-0 flex-1">
            <p className="font-semibold">{r.reason_label}</p>
            <p className="text-sm text-muted">
              {t('walletOrderRef', { order: ltr(r.order_number) })} · {formatDateTime(r.created_at, lang)}
            </p>
          </div>
          <span className="font-bold text-accent">+ {money(r.amount, r.currency, lang)}</span>
        </li>
      )}
    />
  );
}
