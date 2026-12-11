import dayjs from 'dayjs';
import 'dayjs/locale/fr';
import relativeTime from 'dayjs/plugin/relativeTime';

dayjs.extend(relativeTime);
dayjs.locale('fr');

/** « il y a 5 minutes » */
export function depuis(iso: string): string {
  return dayjs(iso).fromNow();
}

/** « mardi 8 décembre 2026 » */
export function jourLong(d?: string | Date): string {
  const t = dayjs(d).format('dddd D MMMM YYYY');
  return t.charAt(0).toUpperCase() + t.slice(1);
}

/** « 08/12/2026 14:05 » */
export function dateHeure(iso: string | null | undefined): string {
  return iso ? dayjs(iso).format('DD/MM/YYYY HH:mm') : '—';
}

/** « 08/12/2026 » */
export function date(iso: string | null | undefined): string {
  return iso ? dayjs(iso).format('DD/MM/YYYY') : '—';
}

/** Bonjour avant 13 h, bon après-midi, bonsoir après 18 h. */
export function salutation(): string {
  const h = new Date().getHours();
  return h < 13 ? 'Bonjour' : h < 18 ? 'Bon après-midi' : 'Bonsoir';
}
