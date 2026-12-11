/** Nombres à la française : « 1 250,5 », montants en francs CFA sans décimales. */
const nombreFr = new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 3 });
const montantFr = new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 0 });

export function qte(n: number | null | undefined, unite?: string | null): string {
  if (n === null || n === undefined) return '—';
  return unite ? `${nombreFr.format(n)} ${unite}` : nombreFr.format(n);
}

export function fcfa(n: number | null | undefined): string {
  if (n === null || n === undefined) return '—';
  return `${montantFr.format(n)} F`;
}

/** « 1,2 M F » pour les grandes valeurs des cartes de chiffres. */
export function fcfaCourt(n: number): string {
  if (Math.abs(n) >= 1e9) return `${(n / 1e9).toLocaleString('fr-FR', { maximumFractionDigits: 1 })} Md F`;
  if (Math.abs(n) >= 1e6) return `${(n / 1e6).toLocaleString('fr-FR', { maximumFractionDigits: 1 })} M F`;
  return fcfa(n);
}

/** Date du jour au format de l'API (AAAA-MM-JJ), heure locale. */
export function aujourdhui(): string {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}
