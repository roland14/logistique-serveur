import type { ArticleResume, Conditionnement } from '../types';

/** Une ligne en cours de saisie (bon d'entrée, de sortie ou transfert). */
export interface LigneSaisie {
  cle: string;
  article: {
    id: string;
    reference: string;
    designation: string;
    unite: string;
    decimales: number;
    mode_suivi: 'AUCUN' | 'SERIE' | 'LOT';
  };
  /** Quantité en unité de base, quand on ne compte pas en conditionnements */
  quantite: number | '';
  /** Conditionnement choisi (carton…) : on saisit alors un nombre de conditionnements */
  conditionnementId: string | null;
  nombre: number | '';
  emplacementId: string | null;
  lot: string;
  datePeremption: string;
  series: string[];
  prixUnitaire: number | '';
}

export type ModeSaisie = 'entree' | 'sortie' | 'transfert';

let compteur = 0;
const nouvelleCle = () => `l${Date.now().toString(36)}${(compteur++).toString(36)}`;

export function depuisArticle(a: ArticleResume, k?: Conditionnement | null): LigneSaisie {
  return {
    cle: nouvelleCle(),
    article: {
      id: a.id,
      reference: a.reference,
      designation: a.designation,
      unite: a.unite.code,
      decimales: a.unite.decimales,
      mode_suivi: a.mode_suivi,
    },
    quantite: a.mode_suivi === 'SERIE' ? '' : k ? '' : 1,
    conditionnementId: a.mode_suivi !== 'SERIE' && k ? k.id : null,
    nombre: a.mode_suivi !== 'SERIE' && k ? 1 : '',
    emplacementId: null,
    lot: '',
    datePeremption: '',
    series: [],
    prixUnitaire: '',
  };
}

/**
 * Ajoute un article lu ou choisi : s'il est déjà sur une ligne « simple » (sans lot ni séries, même conditionnement),
 * on ajoute 1 à cette ligne (scanner trois fois le même carton = 3 cartons) ; sinon nouvelle ligne.
 * Renvoie les lignes et la clé de la ligne touchée.
 */
export function ajouter(lignes: LigneSaisie[], a: ArticleResume, k?: Conditionnement | null): { lignes: LigneSaisie[]; cle: string } {
  const kid = a.mode_suivi !== 'SERIE' && k ? k.id : null;
  const existante = lignes.find(
    (l) => l.article.id === a.id && (a.mode_suivi === 'SERIE' || (l.conditionnementId === kid && !l.lot && l.series.length === 0)),
  );
  if (existante) {
    if (a.mode_suivi === 'SERIE') return { lignes, cle: existante.cle };
    return {
      cle: existante.cle,
      lignes: lignes.map((l) =>
        l.cle !== existante.cle
          ? l
          : kid
            ? { ...l, nombre: (Number(l.nombre) || 0) + 1 }
            : { ...l, quantite: (Number(l.quantite) || 0) + 1 },
      ),
    };
  }
  const n = depuisArticle(a, k);
  return { lignes: [...lignes, n], cle: n.cle };
}

/** Quantité effective de la ligne, pour les contrôles (en unités de base si connue). */
export function quantiteSaisie(l: LigneSaisie): number {
  if (l.article.mode_suivi === 'SERIE') return l.series.length;
  if (l.conditionnementId) return Number(l.nombre) || 0;
  return Number(l.quantite) || 0;
}

/** Problème bloquant sur une ligne (affiché avant l'envoi), ou null. */
export function controler(l: LigneSaisie, mode: ModeSaisie): string | null {
  if (l.article.mode_suivi === 'SERIE' && l.series.length === 0) return 'Scannez ou tapez les numéros de série.';
  if (quantiteSaisie(l) <= 0) return 'Quantité à saisir.';
  if (l.article.mode_suivi === 'LOT' && mode === 'entree' && !l.lot.trim()) return 'Numéro de lot à saisir.';
  return null;
}

/** Ligne au format de l'API. */
export function versApi(l: LigneSaisie, mode: ModeSaisie): Record<string, unknown> {
  const r: Record<string, unknown> = { article_id: l.article.id };
  if (l.emplacementId) r.emplacement_id = l.emplacementId;
  if (l.article.mode_suivi === 'SERIE') {
    r.quantite = l.series.length;
    r.series = l.series;
  } else if (l.conditionnementId) {
    r.conditionnement_id = l.conditionnementId;
    r.nombre = Number(l.nombre);
  } else {
    r.quantite = Number(l.quantite);
  }
  if (l.article.mode_suivi === 'LOT') {
    if (l.lot.trim()) r.lot = l.lot.trim();
    if (mode === 'entree' && l.datePeremption) r.date_peremption = l.datePeremption;
  }
  if (mode === 'entree' && l.prixUnitaire !== '') r.prix_unitaire = Number(l.prixUnitaire);
  return r;
}

/** Petit bip de confirmation (ou d'erreur) pour le scan : utile au magasin quand on ne regarde pas l'écran. */
let audio: AudioContext | null = null;
export function bip(ok = true) {
  try {
    audio ??= new AudioContext();
    const o = audio.createOscillator();
    const g = audio.createGain();
    o.frequency.value = ok ? 1250 : 220;
    o.type = ok ? 'sine' : 'square';
    g.gain.value = 0.08;
    o.connect(g).connect(audio.destination);
    o.start();
    o.stop(audio.currentTime + (ok ? 0.08 : 0.25));
    if ('vibrate' in navigator) navigator.vibrate?.(ok ? 40 : [60, 40, 60]);
  } catch {
    // pas de son possible : tant pis
  }
}
