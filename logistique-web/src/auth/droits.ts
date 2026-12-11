import type { Moi } from '@/api/types';

/**
 * A la permission (sur au moins un site, ou sur le site donné).
 * Même règle que le serveur (Droits::a / aSurSite) ; le serveur reste seul juge : ceci ne sert qu'à l'affichage.
 */
export function peut(moi: Moi | null | undefined, permission: string, siteId?: string | null): boolean {
  const v = moi?.permissions[permission];
  if (v === undefined) return false;
  if (v === '*') return true;
  if (!siteId) return true;
  return v.length === 0 || v.includes(siteId);
}

/** A au moins une des permissions. */
export function peutUne(moi: Moi | null | undefined, permissions: string[], siteId?: string | null): boolean {
  return permissions.length === 0 || permissions.some((p) => peut(moi, p, siteId));
}

/** « Jean-Claude Mabiala » -> « Jean-Claude » ; pour les salutations. */
export function prenom(nomComplet: string): string {
  return nomComplet.trim().split(/\s+/)[0] ?? nomComplet;
}

export function initiales(nomComplet: string): string {
  const mots = nomComplet.trim().split(/\s+/).filter(Boolean);
  return ((mots[0]?.[0] ?? '') + (mots.length > 1 ? mots[mots.length - 1][0] : '')).toUpperCase();
}
