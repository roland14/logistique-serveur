import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/react-query';
import { api } from '@/api/client';
import type { Page } from '@/api/types';
import type { Demande, DemandeResume } from './types';

type Filtres = Record<string, string | number | boolean | null | undefined>;

export const useDemandes = (f: Filtres) =>
  useQuery({
    queryKey: ['demandes', 'liste', f],
    queryFn: ({ signal }) => api.get<Page<DemandeResume>>('/v1/demandes', f, signal),
    placeholderData: keepPreviousData,
  });

export const useDemande = (id: string | undefined) =>
  useQuery({ queryKey: ['demandes', 'detail', id], queryFn: () => api.get<Demande>(`/v1/demandes/${id}`), enabled: !!id });

/** Après une action sur une demande : listes, détail, stock (service = sortie) et accueil à recharger. */
export function useRafraichirDemandes() {
  const client = useQueryClient();
  return () => {
    void client.invalidateQueries({ queryKey: ['demandes'] });
    void client.invalidateQueries({ queryKey: ['stock'] });
    void client.invalidateQueries({ queryKey: ['accueil'] });
  };
}
