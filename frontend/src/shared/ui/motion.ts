import { useEffect, useState } from 'react';

/** True when the visitor asked the system for less motion (autoplay and sweeps stay off then). */
export function useReducedMotion(): boolean {
  const query = '(prefers-reduced-motion: reduce)';
  const [reduced, setReduced] = useState(() =>
    typeof window !== 'undefined' && typeof window.matchMedia === 'function' ? window.matchMedia(query).matches : false,
  );
  useEffect(() => {
    if (typeof window.matchMedia !== 'function') return;
    const media = window.matchMedia(query);
    const update = () => setReduced(media.matches);
    media.addEventListener?.('change', update);
    return () => media.removeEventListener?.('change', update);
  }, []);
  return reduced;
}

/** Calls `tick` every `ms` while `active`, the page is visible and motion is allowed. */
export function useAutoAdvance(tick: () => void, ms: number, active: boolean) {
  const reduced = useReducedMotion();
  useEffect(() => {
    if (!active || reduced) return;
    const id = window.setInterval(() => {
      if (document.visibilityState === 'visible') tick();
    }, ms);
    return () => window.clearInterval(id);
  }, [tick, ms, active, reduced]);
}
