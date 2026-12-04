import 'leaflet/dist/leaflet.css';
import type { Map as LeafletMap, Marker } from 'leaflet';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';

/**
 * Destination + the driver's real reported position (no ETA, no guessed
 * position: until the first `driver.location` event only the destination shows).
 */
export function TrackingMap({
  destination,
  driver,
}: {
  destination: { lat: number; lng: number } | null;
  driver: { lat: number; lng: number } | null;
}) {
  const { t } = useTranslation();
  const el = useRef<HTMLDivElement>(null);
  const map = useRef<LeafletMap | null>(null);
  const markers = useRef<{ dest?: Marker; driver?: Marker; L?: typeof import('leaflet') }>({});
  const [ready, setReady] = useState(false);

  useEffect(() => {
    let disposed = false;
    void import('leaflet').then((L) => {
      if (disposed || !el.current || map.current) return;
      const start = destination ?? driver ?? { lat: 33.5138, lng: 36.2765 };
      const m = L.map(el.current, { zoomControl: true, keyboard: false }).setView([start.lat, start.lng], 14);
      L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
      }).addTo(m);
      map.current = m;
      markers.current.L = L;
      setReady(true);
    });
    return () => {
      disposed = true;
      map.current?.remove();
      map.current = null;
      markers.current = {};
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  useEffect(() => {
    const L = markers.current.L;
    const m = map.current;
    if (!ready || !L || !m) return;
    const icon = (color: string, label: string) =>
      L.divIcon({
        className: '',
        html: `<span role="img" aria-label="${label}" style="display:block;width:22px;height:22px;border-radius:9999px;background:${color};border:3px solid #fff;box-shadow:0 1px 4px rgba(0,0,0,.4)"></span>`,
        iconSize: [22, 22],
        iconAnchor: [11, 11],
      });
    if (destination) {
      if (!markers.current.dest)
        markers.current.dest = L.marker([destination.lat, destination.lng], {
          icon: icon('#075c3d', t('yourAddress')),
          keyboard: false,
        }).addTo(m);
      else markers.current.dest.setLatLng([destination.lat, destination.lng]);
    }
    if (driver) {
      if (!markers.current.driver)
        markers.current.driver = L.marker([driver.lat, driver.lng], {
          icon: icon('#d8ac55', t('driverMarker')),
          keyboard: false,
        }).addTo(m);
      else markers.current.driver.setLatLng([driver.lat, driver.lng]);
    }
    const points = [destination, driver].filter((p): p is { lat: number; lng: number } => Boolean(p));
    if (points.length === 2)
      m.fitBounds(L.latLngBounds(points.map((p) => [p.lat, p.lng])), { padding: [40, 40], maxZoom: 16 });
    else if (points[0]) m.setView([points[0].lat, points[0].lng], m.getZoom());
  }, [ready, destination?.lat, destination?.lng, driver?.lat, driver?.lng, t, destination, driver]);

  return (
    <div
      ref={el}
      className="h-64 w-full overflow-hidden rounded-card border border-line sm:h-80"
      role="region"
      aria-label={t('trackingMapTitle')}
    />
  );
}
