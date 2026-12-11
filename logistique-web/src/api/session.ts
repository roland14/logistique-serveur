import type { Paire } from './types';

/**
 * Jetons de connexion, gardés dans le navigateur et partagés entre les onglets.
 *
 * Le serveur n'accepte qu'une seule fois chaque jeton de renouvellement : s'il est présenté deux fois, il croit à un vol
 * et ferme toutes les sessions du compte. Deux onglets ne doivent donc jamais renouveler en même temps avec le même
 * jeton. Le renouvellement passe par un verrou du navigateur (Web Locks) et relit les jetons juste avant : si un autre
 * onglet vient de renouveler, on reprend simplement ses jetons.
 */

const CLE = 'logistique.session';

export interface SessionStockee {
  acces: string;
  expireA: number; // horodatage (ms) d'expiration du jeton d'accès
  renouvellement: string;
}

export function lire(): SessionStockee | null {
  try {
    const brut = localStorage.getItem(CLE);
    return brut ? (JSON.parse(brut) as SessionStockee) : null;
  } catch {
    return null;
  }
}

export function enregistrer(p: Paire): SessionStockee {
  const s: SessionStockee = {
    acces: p.jeton_acces,
    // 30 s de marge : on renouvelle un peu avant l'expiration réelle
    expireA: Date.now() + (p.expire_dans - 30) * 1000,
    renouvellement: p.jeton_renouvellement,
  };
  try {
    localStorage.setItem(CLE, JSON.stringify(s));
  } catch {
    // stockage plein ou interdit (navigation privée stricte) : la session reste valable jusqu'au rechargement
  }
  return s;
}

export function effacer(): void {
  try {
    localStorage.removeItem(CLE);
  } catch {
    // rien à faire
  }
}

/** Exécute fn seul (un onglet à la fois) quand le navigateur le permet. */
export async function sousVerrou<T>(fn: () => Promise<T>): Promise<T> {
  const verrous = (navigator as Navigator & { locks?: LockManager }).locks;
  if (verrous?.request) {
    return verrous.request('logistique-renouvellement', fn) as Promise<T>;
  }
  return fn();
}

/** Prévient quand la session disparaît dans un autre onglet (déconnexion). */
export function surChangementAilleurs(rappel: (s: SessionStockee | null) => void): () => void {
  const ecouteur = (e: StorageEvent) => {
    if (e.key === CLE) rappel(lire());
  };
  window.addEventListener('storage', ecouteur);
  return () => window.removeEventListener('storage', ecouteur);
}
