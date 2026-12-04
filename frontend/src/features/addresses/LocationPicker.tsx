import 'leaflet/dist/leaflet.css';
import type { Map as LeafletMap } from 'leaflet';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { City } from '@/shared/api/types';
import { Icon } from '@/shared/ui/Icon';
import { useErrorMessage } from '@/shared/ui/kit';
import { Spinner } from '@/shared/ui/states';
import { detectCity, useCities } from './api';

export interface PickedLocation {
  lat: number;
  lng: number;
  city: City;
}

type Check =
  | { state: 'idle' }
  | { state: 'checking' }
  | { state: 'inside'; city: City }
  | { state: 'outside' }
  | { state: 'error'; message: string };

const DAMASCUS: [number, number] = [33.5138, 36.2765];

function toNumber(v: string | number): number {
  return typeof v === 'number' ? v : Number.parseFloat(v);
}

/**
 * F11 picker: OpenStreetMap tiles (attribution shown), pin fixed at the map
 * centre, city chips, optional browser geolocation, and a `cities/detect`
 * check after every move. Nothing is saved until Confirm.
 */
export function LocationPicker({
  initial,
  onConfirm,
  onCancel,
}: {
  initial?: { lat: number; lng: number } | null;
  onConfirm: (location: PickedLocation) => void;
  onCancel: () => void;
}) {
  const { t } = useTranslation();
  const errorMessage = useErrorMessage();
  const cities = useCities();
  const container = useRef<HTMLDivElement>(null);
  const map = useRef<LeafletMap | null>(null);
  const [center, setCenter] = useState<{ lat: number; lng: number } | null>(initial ?? null);
  const [check, setCheck] = useState<Check>({ state: 'idle' });
  const [tilesFailed, setTilesFailed] = useState(false);
  const [geo, setGeo] = useState<'idle' | 'finding' | 'denied' | 'unavailable'>('idle');

  // Create the map once.
  useEffect(() => {
    let disposed = false;
    void import('leaflet').then((L) => {
      if (disposed || !container.current || map.current) return;
      const start = initial ? ([initial.lat, initial.lng] as [number, number]) : DAMASCUS;
      const m = L.map(container.current, { zoomControl: true, attributionControl: true }).setView(
        start,
        initial ? 16 : 12,
      );
      const tiles = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
      });
      let errors = 0;
      tiles.on('tileerror', () => {
        errors += 1;
        if (errors > 4) setTilesFailed(true);
      });
      tiles.on('tileload', () => setTilesFailed(false));
      tiles.addTo(m);
      m.on('moveend', () => {
        const c = m.getCenter();
        setCenter({ lat: Number(c.lat.toFixed(7)), lng: Number(c.lng.toFixed(7)) });
      });
      map.current = m;
      const c = m.getCenter();
      setCenter({ lat: c.lat, lng: c.lng });
    });
    return () => {
      disposed = true;
      map.current?.remove();
      map.current = null;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Check the served city after each move (debounced; stale answers are dropped).
  useEffect(() => {
    if (!center) return;
    const controller = new AbortController();
    const id = setTimeout(() => {
      setCheck({ state: 'checking' });
      detectCity(center.lat, center.lng, controller.signal).then(
        (city) => setCheck(city ? { state: 'inside', city } : { state: 'outside' }),
        (error: unknown) => {
          if (!controller.signal.aborted) setCheck({ state: 'error', message: errorMessage(error) });
        },
      );
    }, 450);
    return () => {
      clearTimeout(id);
      controller.abort();
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [center?.lat, center?.lng]);

  function flyTo(lat: number, lng: number, zoom = 16) {
    map.current?.setView([lat, lng], zoom);
  }

  function useMyLocation() {
    if (!('geolocation' in navigator)) {
      setGeo('unavailable');
      return;
    }
    setGeo('finding');
    navigator.geolocation.getCurrentPosition(
      (pos) => {
        setGeo('idle');
        flyTo(pos.coords.latitude, pos.coords.longitude, 17);
      },
      (err) => setGeo(err.code === err.PERMISSION_DENIED ? 'denied' : 'unavailable'),
      { enableHighAccuracy: true, timeout: 10_000, maximumAge: 60_000 },
    );
  }

  return (
    <div className="flex flex-col gap-3">
      <p className="text-sm text-muted">{t('locationMoveMap')}</p>
      {cities.data?.length ? (
        <div className="scrollbar-none -mx-1 flex gap-2 overflow-x-auto px-1 pb-1">
          {cities.data.map((city) => (
            <button
              key={city.id}
              type="button"
              className="btn-secondary btn-sm shrink-0"
              onClick={() => flyTo(toNumber(city.center_lat), toNumber(city.center_lng), 13)}
            >
              {city.name}
            </button>
          ))}
        </div>
      ) : null}
      <div className="relative h-[52dvh] min-h-72 overflow-hidden rounded-card border border-line">
        <div ref={container} className="absolute inset-0" role="application" aria-label={t('addressLocationLabel')} />
        <div className="pointer-events-none absolute inset-0 z-[500] flex items-center justify-center">
          <Icon name="pin" filled className="mb-8 size-10 text-primary drop-shadow" />
        </div>
        <button
          type="button"
          className="btn-primary btn-sm absolute end-3 bottom-8 z-[500] shadow-lg"
          onClick={useMyLocation}
          disabled={geo === 'finding'}
        >
          {geo === 'finding' ? <Spinner className="size-4" /> : <Icon name="gps" className="size-4" />}
          {t('locationUseMine')}
        </button>
        {tilesFailed ? (
          <p role="alert" className="absolute inset-x-3 top-3 z-[500] rounded-chip bg-surface p-2 text-sm shadow">
            {t('mapTilesFailed')}
          </p>
        ) : null}
      </div>
      {geo === 'denied' ? <p className="text-sm text-danger">{t('locationDenied')}</p> : null}
      {geo === 'unavailable' ? <p className="text-sm text-danger">{t('locationUnavailable')}</p> : null}
      <p aria-live="polite" className="min-h-6 text-sm font-semibold">
        {check.state === 'checking' ? (
          <span className="text-muted">{t('locationChecking')}</span>
        ) : check.state === 'inside' ? (
          <span className="text-accent">{t('locationInCity', { city: check.city.name })}</span>
        ) : check.state === 'outside' ? (
          <span className="text-danger">{t('locationOutside')}</span>
        ) : check.state === 'error' ? (
          <span className="text-danger">{check.message}</span>
        ) : null}
      </p>
      <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
        <button type="button" className="btn-secondary" onClick={onCancel}>
          {t('cancel')}
        </button>
        <button
          type="button"
          className="btn-primary"
          disabled={check.state !== 'inside' || !center}
          onClick={() => {
            if (check.state === 'inside' && center) onConfirm({ ...center, city: check.city });
          }}
        >
          {t('locationConfirm')}
        </button>
      </div>
    </div>
  );
}
