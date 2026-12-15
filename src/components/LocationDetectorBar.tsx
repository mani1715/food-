import { useEffect, useRef, useState } from 'react';
import { Navigation } from 'lucide-react';
import type { UserLocation } from '../types';

type Address = Pick<UserLocation, 'address' | 'city' | 'pincode'>;

export function LocationDetectorBar({ onDetect }: { onDetect: (place: Address) => void }) {
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState('');
  const current = useRef<AbortController>();
  useEffect(() => () => current.current?.abort(), []);

  async function detect() {
    if (!navigator.geolocation || !window.isSecureContext) {
      setMessage('Location is unavailable in this browser. Enter your address manually.');
      return;
    }
    const request = new AbortController();
    current.current = request;
    setBusy(true);
    setMessage('Allow location access when your browser asks.');
    let timer: number | undefined;
    try {
      const { coords } = await new Promise<GeolocationPosition>((resolve, reject) =>
        navigator.geolocation.getCurrentPosition(resolve, reject,
          { enableHighAccuracy: true, maximumAge: 60000, timeout: 12000 }));
      if (request.signal.aborted) return;
      setMessage('Looking up your area…');
      timer = window.setTimeout(() => request.abort(), 10000);
      const params = new URLSearchParams({ format: 'jsonv2', lat: coords.latitude.toFixed(4),
        lon: coords.longitude.toFixed(4), zoom: '18', addressdetails: '1', 'accept-language': 'en' });
      const response = await fetch('https://nominatim.openstreetmap.org/reverse?' + params, {
        signal: request.signal, credentials: 'omit', referrerPolicy: 'origin'
      });
      if (!response.ok) throw new Error();
      const { address: a } = await response.json();
      if (!a || a.country_code !== 'in') throw new Error();
      const city = a.city || a.town || a.village || a.municipality || a.city_district || a.district || a.state_district || '';
      const pincode = /^[1-9]\d{5}$/.test(a.postcode) ? a.postcode : '';
      const address = [...new Set([a.house_number, a.road, a.neighbourhood, a.residential, a.suburb].filter(Boolean))].join(', ');
      if (!address && !city && !pincode) throw new Error();
      if (request.signal.aborted) return;
      onDetect({ address, city, pincode });
      setMessage('Check your street, house number and PIN before saving.');
    } catch (error) {
      const code = (error as GeolocationPositionError)?.code;
      setMessage(code === 1 ? 'Location is blocked. Allow location in browser site settings or enter your address manually.'
        : 'Could not locate your address. Check device location services, retry or enter it manually.');
    } finally {
      window.clearTimeout(timer);
      setBusy(false);
    }
  }

  return <div className="space-y-1.5 text-left">
    <button type="button" disabled={busy} onClick={detect}
      className="flex min-h-11 w-full items-center justify-center gap-2 rounded-xl bg-black px-4 py-3 text-sm font-bold text-white disabled:opacity-60">
      <Navigation className="h-4 w-4" />{busy ? 'Locating…' : 'Use my current location'}
    </button>
    <p className="text-xs leading-relaxed text-neutral-600" role="status">
      {message || 'Uses your device location and OpenStreetMap to suggest an address.'}
    </p>
  </div>;
}
