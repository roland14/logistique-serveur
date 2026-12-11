import { createContext, useContext, useEffect, useMemo, useState, type ReactNode } from 'react';
import type { SiteCourt } from '@/api/types';
import { useMoi } from './AuthProvider';

/**
 * Site de travail choisi en haut de l'écran. null = « Tous mes sites » (possible seulement avec plusieurs sites).
 * Le choix est gardé sur l'appareil : la tablette du magasin de Pointe-Noire reste sur Pointe-Noire.
 */
interface SiteCourant {
  sites: SiteCourt[];
  siteId: string | null;
  site: SiteCourt | null;
  choisir: (id: string | null) => void;
}

const Contexte = createContext<SiteCourant | null>(null);
const CLE = 'logistique.site';

export function SiteProvider({ children }: { children: ReactNode }) {
  const moi = useMoi();
  const sites = moi.sites;
  const [siteId, setSiteId] = useState<string | null>(() => {
    try {
      return localStorage.getItem(CLE);
    } catch {
      return null;
    }
  });

  // Choix plus valable (site retiré des droits) ou un seul site : on corrige.
  useEffect(() => {
    if (sites.length === 1 && siteId !== sites[0].id) setSiteId(sites[0].id);
    else if (siteId && !sites.some((s) => s.id === siteId)) setSiteId(null);
  }, [sites, siteId]);

  useEffect(() => {
    try {
      if (siteId) localStorage.setItem(CLE, siteId);
      else localStorage.removeItem(CLE);
    } catch {
      // rien
    }
  }, [siteId]);

  const valeur = useMemo<SiteCourant>(
    () => ({ sites, siteId, site: sites.find((s) => s.id === siteId) ?? null, choisir: setSiteId }),
    [sites, siteId],
  );

  return <Contexte.Provider value={valeur}>{children}</Contexte.Provider>;
}

export function useSite(): SiteCourant {
  const c = useContext(Contexte);
  if (!c) throw new Error('useSite hors de SiteProvider');
  return c;
}
