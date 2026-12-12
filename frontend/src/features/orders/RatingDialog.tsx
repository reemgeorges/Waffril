import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { Order, SavedRating } from '@/shared/api/types';
import { Modal } from '@/shared/ui/Dialog';
import { TextArea } from '@/shared/ui/Field';
import { Icon } from '@/shared/ui/Icon';
import { useErrorMessage } from '@/shared/ui/kit';
import { Spinner } from '@/shared/ui/states';
import { useToast } from '@/shared/ui/Toast';
import { useOrderActions } from './api';

const MAX_COMMENT = 1000;

/** Unicode code points, as the server counts (≤ 1000). */
// eslint-disable-next-line react-refresh/only-export-components
export function commentLength(text: string): number {
  return [...text].length;
}

export function StarPicker({ value, onChange, name }: { value: number; onChange: (v: number) => void; name: string }) {
  const { t } = useTranslation();
  const labels = [t('ratingStar1'), t('ratingStar2'), t('ratingStar3'), t('ratingStar4'), t('ratingStar5')];
  return (
    <fieldset>
      <legend className="sr-only">{t('ratingPickStars')}</legend>
      <div className="flex justify-center gap-1" dir="ltr">
        {[1, 2, 3, 4, 5].map((n) => (
          <label
            key={n}
            className="cursor-pointer rounded-chip p-1 has-[:focus-visible]:outline-3 has-[:focus-visible]:outline-gold"
          >
            <input
              type="radio"
              name={name}
              value={n}
              checked={value === n}
              onChange={() => onChange(n)}
              className="sr-only"
              aria-label={`${t('ratingStarSemantics', { count: n })} – ${labels[n - 1]}`}
            />
            <Icon name="star" filled={n <= value} className={`size-9 ${n <= value ? 'text-gold' : 'text-line'}`} />
          </label>
        ))}
      </div>
      <p className="mt-1 min-h-6 text-center font-semibold" aria-live="polite">
        {value ? labels[value - 1] : t('ratingPickStars')}
      </p>
    </fieldset>
  );
}

/**
 * F42/F43: order and driver ratings, each submitted on its own through
 * PUT orders/{id}/rating and PUT orders/{id}/driver-rating. Never sends a driver id.
 */
export function RatingDialog({
  order,
  open,
  onOpenChange,
  initialTarget,
}: {
  order: Order;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  initialTarget?: 'order' | 'driver';
}) {
  const { t } = useTranslation();
  const ratings = order.ratings;
  return (
    <Modal open={open} onOpenChange={onOpenChange} title={t('ratingScreenTitle')} description={t('ratingInstructions')}>
      {ratings ? (
        <div className="flex flex-col gap-5">
          {ratings.can_rate_order || ratings.order ? (
            <RatingForm
              key="order"
              orderId={order.id}
              target="order"
              saved={ratings.order}
              canRate={ratings.can_rate_order}
              autoFocus={initialTarget !== 'driver'}
            />
          ) : null}
          {ratings.can_rate_driver || ratings.driver ? (
            <RatingForm
              key="driver"
              orderId={order.id}
              target="driver"
              saved={ratings.driver}
              canRate={ratings.can_rate_driver}
              driverName={order.driver?.first_name}
              autoFocus={initialTarget === 'driver'}
            />
          ) : null}
          <button type="button" className="btn-secondary" onClick={() => onOpenChange(false)}>
            {t('ratingDone')}
          </button>
        </div>
      ) : (
        <p>{t('ratingUnavailable')}</p>
      )}
    </Modal>
  );
}

export function RatingForm({
  orderId,
  target,
  saved,
  canRate,
  driverName,
  autoFocus,
  startEditing = false,
}: {
  orderId: number;
  target: 'order' | 'driver';
  saved: SavedRating | null;
  canRate: boolean;
  driverName?: string | undefined;
  autoFocus?: boolean;
  startEditing?: boolean;
}) {
  const { t } = useTranslation();
  const toast = useToast();
  const errorMessage = useErrorMessage();
  const actions = useOrderActions(orderId);
  const mutation = target === 'order' ? actions.rateOrder : actions.rateDriver;
  const [editing, setEditing] = useState(!saved || startEditing);
  const [rating, setRating] = useState(saved?.rating ?? 0);
  const [comment, setComment] = useState(saved?.comment ?? '');
  const [error, setError] = useState<string | null>(null);
  const tooLong = commentLength(comment) > MAX_COMMENT;
  const title = target === 'order' ? t('rateOrderTitle') : t('rateDriverTitle');

  return (
    <section className="p-3" aria-label={title}>
      <div className="flex items-center gap-2">
        <span className="flex size-[38px] shrink-0 items-center justify-center rounded-full bg-chip text-accent">
          <Icon name={target === 'order' ? 'receipt' : 'scooter'} />
        </span>
        <h3 className="flex-1 font-bold">{title}</h3>
        {saved && !editing ? (
          <span className="flex items-center gap-1 text-xs font-semibold text-accent">
            <Icon name="check" className="size-3.5" />
            {t('ratingSavedLabel')}
          </span>
        ) : null}
      </div>
      <p className="mb-3 text-sm text-muted">
        {target === 'order'
          ? t('rateOrderSubtitle')
          : driverName
            ? t('ratingDriverName', { name: driverName })
            : t('rateDriverSubtitle')}
      </p>
      {!editing && saved ? (
        <div className="flex flex-col items-center gap-2">
          <div
            className="flex gap-1"
            dir="ltr"
            role="img"
            aria-label={t('ratingStarSemantics', { count: saved.rating })}
          >
            {[1, 2, 3, 4, 5].map((n) => (
              <Icon
                key={n}
                name="star"
                filled={n <= saved.rating}
                className={`size-6 ${n <= saved.rating ? 'text-gold' : 'text-line'}`}
              />
            ))}
          </div>
          {saved.comment ? <p className="text-center text-sm">{saved.comment}</p> : null}
          {canRate ? (
            <button type="button" className="btn-ghost text-accent" onClick={() => setEditing(true)}>
              {t('ratingEdit')}
            </button>
          ) : null}
        </div>
      ) : canRate ? (
        <form
          className="flex flex-col gap-3"
          onSubmit={(e) => {
            e.preventDefault();
            if (!rating) {
              setError(t('ratingPickStars'));
              return;
            }
            if (tooLong) return;
            setError(null);
            mutation.mutate(
              { rating, comment: comment.trim() ? comment.trim() : null },
              {
                onSuccess: () => {
                  toast.show(t('ratingSavedFeedback'));
                  setEditing(false);
                },
                onError: (err) => setError(errorMessage(err)),
              },
            );
          }}
        >
          <StarPicker value={rating} onChange={setRating} name={`stars-${target}`} />
          <TextArea
            label={t('ratingCommentHint')}
            value={comment}
            onChange={(e) => setComment(e.target.value)}
            error={tooLong ? t('ratingCommentTooLong') : null}
            hint={`${commentLength(comment)}/${MAX_COMMENT}`}
            autoFocus={autoFocus}
          />
          {error ? (
            <p role="alert" className="text-sm text-danger">
              {error}
            </p>
          ) : null}
          <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
            {saved ? (
              <button type="button" className="btn-secondary" onClick={() => setEditing(false)}>
                {t('ratingCancelEdit')}
              </button>
            ) : null}
            <button
              type="submit"
              className="btn-primary"
              disabled={mutation.isPending || tooLong}
              aria-busy={mutation.isPending}
            >
              {mutation.isPending ? <Spinner className="size-4" /> : null}
              {saved ? t('ratingSaveChanges') : target === 'order' ? t('ratingSubmitOrder') : t('ratingSubmitDriver')}
            </button>
          </div>
        </form>
      ) : (
        <p className="text-sm text-muted">{t('ratingNotRated')}</p>
      )}
    </section>
  );
}
