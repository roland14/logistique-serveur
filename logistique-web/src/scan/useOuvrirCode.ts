import { notifications } from '@mantine/notifications';
import { useCallback } from 'react';
import { useNavigate } from 'react-router';
import { api, messageErreur } from '@/api/client';
import type { Recherche } from '@/api/types';
import { useSite } from '@/auth/SiteProvider';

/**
 * Ce qui se passe quand on scanne ou qu'on valide la recherche :
 * un seul élément correspond exactement -> on ouvre sa fiche ; sinon -> page des résultats.
 */
export function useOuvrirCode() {
  const naviguer = useNavigate();
  const { siteId } = useSite();

  return useCallback(
    async (saisie: string) => {
      const q = saisie.trim();
      if (q.length < 2) return;
      try {
        const r = await api.get<Recherche>('/v1/recherche', { q, site_id: siteId });
        if (r.exact && r.resultats[0]) naviguer(r.resultats[0].lien);
        else naviguer(`/recherche?q=${encodeURIComponent(q)}`);
      } catch (e) {
        notifications.show({ color: 'red', title: 'Recherche impossible', message: messageErreur(e) });
      }
    },
    [naviguer, siteId],
  );
}
