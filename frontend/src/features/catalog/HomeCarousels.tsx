import { useCallback, useEffect, useRef, useState, type PointerEvent, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import type { BranchSummary, Slider, StoreCategory } from '@/shared/api/types';
import { currentLanguage } from '@/shared/i18n';
import { Icon } from '@/shared/ui/Icon';
import { Img } from '@/shared/ui/kit';
import { useAutoAdvance } from '@/shared/ui/motion';
import { PlusBadge, storeState } from './components';

/**
 * Home promotional carousel, as in the app (home_slider.dart): full-width 2.15:1 banners that
 * swipe in the reading direction, auto-advance every 5 s while visible and untouched (never with
 * reduced motion) and loop; the current page is a longer pill in the primary tone.
 */
export function HomeSlider({ slides, extras }: { slides: Slider[]; extras: { id: string; node: ReactNode }[] }) {
  const { t } = useTranslation();
  const pages: { id: string; node: ReactNode }[] = [
    ...slides.map((slide) => ({ id: `s${slide.id}`, node: <SlideBanner slide={slide} /> })),
    ...extras,
  ];
  const count = pages.length;
  const [index, setIndex] = useState(0);
  const [paused, setPaused] = useState(false);
  const start = useRef<number | null>(null);
  const rtl = currentLanguage() === 'ar';
  const next = useCallback(() => setIndex((i) => (i + 1) % Math.max(count, 1)), [count]);
  useAutoAdvance(next, 5000, count > 1 && !paused);
  useEffect(() => {
    if (index >= count) setIndex(0);
  }, [count, index]);

  function onPointerDown(e: PointerEvent) {
    start.current = e.clientX;
    setPaused(true);
  }
  function onPointerUp(e: PointerEvent) {
    if (start.current === null) return;
    const dx = (e.clientX - start.current) * (rtl ? -1 : 1);
    start.current = null;
    if (Math.abs(dx) > 40) setIndex((i) => (dx < 0 ? (i + 1) % count : (i - 1 + count) % count));
  }

  if (!count) return null;
  return (
    <section
      aria-roledescription="carousel"
      aria-label={t('homeSlidesLabel')}
      onMouseEnter={() => setPaused(true)}
      onMouseLeave={() => setPaused(false)}
      onFocus={() => setPaused(true)}
      onBlur={() => setPaused(false)}
    >
      <div
        className="relative mx-auto aspect-[2.15/1] max-h-[380px] w-full touch-pan-y overflow-hidden rounded-[22px] shadow-[0_8px_22px_-10px_rgba(5,61,46,0.35)]"
        onPointerDown={onPointerDown}
        onPointerUp={onPointerUp}
        onPointerCancel={() => (start.current = null)}
      >
        <div
          className="flex h-full transition-transform duration-[380ms] ease-[cubic-bezier(0.33,1,0.68,1)] motion-reduce:transition-none"
          style={{ transform: `translateX(${(rtl ? 1 : -1) * index * 100}%)` }}
        >
          {pages.map((page, i) => (
            <div
              key={page.id}
              role="group"
              aria-roledescription="slide"
              aria-label={t('homeSlidePosition', { index: i + 1, count })}
              aria-hidden={i !== index}
              inert={i !== index}
              className="h-full w-full shrink-0"
            >
              {page.node}
            </div>
          ))}
        </div>
      </div>
      {count > 1 ? (
        <div className="mt-2 flex justify-center gap-1.5">
          {pages.map((page, i) => (
            <button
              key={page.id}
              type="button"
              aria-label={t('homeSlidePosition', { index: i + 1, count })}
              aria-current={i === index}
              onClick={() => setIndex(i)}
              className="flex h-6 items-center"
            >
              <span
                className={`block h-1.5 rounded-full transition-all duration-200 ${i === index ? 'w-[18px] bg-primary' : 'w-1.5 bg-muted/30'}`}
              />
            </button>
          ))}
        </div>
      ) : null}
    </section>
  );
}

function SlideBanner({ slide }: { slide: Slider }) {
  const { t } = useTranslation();
  const target = slide.action === 'store' && slide.store?.branch_id ? `/stores/${slide.store.branch_id}` : null;
  const body = (
    <div className="relative size-full">
      <Img src={slide.image_url} alt="" icon="tag" className="absolute inset-0 size-full" />
      {slide.title || slide.subtitle || target ? (
        <>
          <div className="absolute inset-0 bg-gradient-to-t from-black/70 via-black/15 to-transparent" />
          <div className="absolute inset-x-0 bottom-0 p-4 text-white sm:p-6">
            {slide.title ? <h3 className="text-lg font-bold sm:text-2xl">{slide.title}</h3> : null}
            {slide.subtitle ? <p className="text-sm text-white/85 sm:text-base">{slide.subtitle}</p> : null}
            {target ? (
              <span className="mt-2 inline-flex items-center gap-1 rounded-chip bg-gold px-3 py-1 text-sm font-bold text-on-gold">
                {t('homeSlideOpenStore')}
                <Icon name="chevron" className="size-4" />
              </span>
            ) : null}
          </div>
        </>
      ) : null}
    </div>
  );
  return target ? (
    <Link to={target} draggable={false} className="block size-full">
      {body}
    </Link>
  ) : (
    body
  );
}

/**
 * Home category wheel, as in the app (home_category_carousel.dart): a pale mint strip; the card
 * nearest the middle is the selected one (deep emerald, thin gold outline, a little larger, round
 * photo), neighbours shrink with their distance. Scrolling rotates it; it also turns by itself
 * every few seconds while untouched (never with reduced motion).
 */
export function CategoryWheel({ categories }: { categories: StoreCategory[] }) {
  const ref = useRef<HTMLDivElement>(null);
  const [paused, setPaused] = useState(false);
  const [extent, setExtent] = useState(80);

  // The app's wheel is endless: the first category stands in the middle with cards on both sides.
  const before = Math.floor((categories.length - 1) / 2);
  const ring = before > 0 ? [...categories.slice(-before), ...categories.slice(0, -before)] : categories;

  const paint = useCallback(() => {
    const el = ref.current;
    if (!el) return;
    const box = el.getBoundingClientRect();
    const center = box.left + box.width / 2;
    el.querySelectorAll<HTMLElement>('[data-wheel-card]').forEach((card) => {
      const r = card.getBoundingClientRect();
      const d = Math.abs(r.left + r.width / 2 - center) / r.width;
      const selected = Math.max(0, 1 - d);
      const scale = d < 1 ? 1.08 - 0.12 * d : Math.max(0.86, 0.96 - 0.1 * (d - 1));
      card.style.setProperty('--sel', selected.toFixed(3));
      card.style.transform = `scale(${scale.toFixed(3)})`;
    });
  }, []);

  useEffect(() => {
    const el = ref.current;
    if (!el) return;
    const measure = () => {
      setExtent(Math.min(Math.max(el.clientWidth * 0.19, 64), 104));
      paint();
    };
    measure();
    if (typeof ResizeObserver === 'undefined') return;
    const observer = new ResizeObserver(measure);
    observer.observe(el);
    return () => observer.disconnect();
  }, [paint, categories.length]);

  useEffect(() => {
    const el = ref.current;
    if (!el || before <= 0) return;
    const dir = getComputedStyle(el).direction === 'rtl' ? -1 : 1;
    el.scrollLeft = dir * before * (extent + 10);
    paint();
  }, [before, extent, paint]);

  const turn = useCallback(() => {
    const el = ref.current;
    if (!el) return;
    const max = el.scrollWidth - el.clientWidth;
    const step = extent + 10;
    const position = Math.abs(el.scrollLeft);
    const dir = getComputedStyle(el).direction === 'rtl' ? -1 : 1;
    const target = position + step > max + 2 ? 0 : position + step;
    el.scrollTo({ left: dir * target, behavior: 'smooth' });
  }, [extent]);
  useAutoAdvance(turn, 3500, categories.length > 2 && !paused);

  return (
    <div
      className="-mx-4 px-4 sm:mx-0 sm:px-0"
      onMouseEnter={() => setPaused(true)}
      onMouseLeave={() => setPaused(false)}
      onTouchStart={() => setPaused(true)}
      onFocus={() => setPaused(true)}
      onBlur={() => setPaused(false)}
    >
      <div className="rounded-[26px] border border-accent/15 bg-[color-mix(in_srgb,var(--wf-chip)_88%,var(--wf-accent))] shadow-[0_4px_16px_-6px_rgba(0,0,0,0.05)] dark:bg-chip">
        <div
          ref={ref}
          onScroll={paint}
          className="scrollbar-none flex snap-x snap-mandatory items-center gap-2.5 overflow-x-auto py-3"
          style={{ paddingInline: `calc(50% - ${extent / 2}px)` }}
        >
          {ring.map((c) => (
            <Link
              key={c.id}
              data-wheel-card
              to={`/stores?category=${c.id}`}
              style={{ width: extent, ['--sel' as string]: 0 }}
              className="wheel-card flex shrink-0 snap-center flex-col items-center gap-0.5 rounded-2xl border p-1 transition-transform duration-150 ease-out motion-reduce:transition-none"
            >
              <span className="wheel-photo block aspect-square w-full overflow-hidden">
                <Img src={c.image_url} alt="" icon="grid" className="size-full" />
              </span>
              <span className="wheel-label w-full truncate text-center text-[11.5px] leading-tight font-bold">
                {c.name}
              </span>
            </Link>
          ))}
        </div>
      </div>
    </div>
  );
}

/**
 * Suggested store, as in the app (2026-12-06): the store photo (its cover, or the
 * logo when it has none) fills the rounded card; a frosted
 * open/closed badge in the top start corner, the PLUS discount in the other, and a dark glass panel
 * at the bottom with the name (white) and the branch / categories (champagne).
 */
export function HomeStoreTile({ branch }: { branch: BranchSummary }) {
  const { t } = useTranslation();
  const categories = branch.store.categories?.map((c) => c.name).join(' · ');
  const state = storeState(branch);
  return (
    <Link
      to={`/stores/${branch.id}`}
      className="group relative block aspect-[0.92] w-[46%] max-w-60 shrink-0 snap-start overflow-hidden rounded-card shadow-[0_8px_20px_-10px_rgba(0,0,0,0.35)] sm:w-52"
    >
      <Img
        src={branch.store.image_url ?? branch.store.logo_url}
        thumb={branch.store.image_url ? branch.store.image_thumb_url : branch.store.logo_thumb_url}
        fallback={branch.store.logo_url}
        alt=""
        icon="store"
        className="absolute inset-0 size-full transition-transform duration-[380ms] group-hover:scale-105"
      />
      <span className="absolute inset-x-0 bottom-0 h-3/5 bg-gradient-to-t from-[#07120e] via-[#07120e]/80 to-transparent" />
      <span className="absolute top-2 start-2 inline-flex items-center gap-1.5 rounded-[10px] border border-white/20 bg-gradient-to-b from-[#14201b]/60 to-[#0b1410]/70 px-2 py-0.5 text-xs font-semibold text-white">
        <span
          className={`size-[7px] rounded-full ${state === 'open' ? 'bg-[#3ccb7f] shadow-[0_0_4px_#3ccb7f]' : state === 'paused' ? 'bg-gold shadow-[0_0_4px_#d8ac55]' : 'bg-[#e5484d] shadow-[0_0_4px_#e5484d]'}`}
        />
        {state === 'open' ? t('storeCardOpen') : state === 'paused' ? t('storeNotTakingOrders') : t('closedNow')}
      </span>
      <PlusBadge percent={branch.store.plus_discount_percent} className="absolute end-2 top-2" />
      <span className="absolute inset-x-0 bottom-0 p-2.5">
        <span className="block truncate text-sm font-bold text-white">{branch.store.name}</span>
        <span className="block truncate text-xs text-[#e3c88e]">
          {[branch.name, categories].filter(Boolean).join(' · ')}
        </span>
      </span>
    </Link>
  );
}
