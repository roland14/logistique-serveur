import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api } from './client';
import type { Accueil, CompteurNotifications, Notification, Page, Recherche } from './types';

/** Requêtes partagées par plusieurs écrans (les écrans de chaque module auront les leurs). */

export function useAccueil(siteId: string | null) {
  return useQuery({
    queryKey: ['accueil', siteId],
    queryFn: ({ signal }) => api.get<Accueil>('/v1/accueil', { site_id: siteId }, signal),
    refetchInterval: 120_000,
  });
}

export function useCompteurNotifications() {
  return useQuery({
    queryKey: ['notifications', 'compteur'],
    queryFn: ({ signal }) => api.get<CompteurNotifications>('/v1/notifications/compteur', undefined, signal),
    refetchInterval: 60_000,
    refetchIntervalInBackground: false,
  });
}

export function useNotifications(page: number, nonLues: boolean, taille = 20) {
  return useQuery({
    queryKey: ['notifications', 'liste', page, nonLues, taille],
    queryFn: ({ signal }) => api.get<Page<Notification>>('/v1/notifications', { page, taille, non_lues: nonLues || undefined }, signal),
    placeholderData: keepPreviousData,
  });
}

export function useMarquerLue() {
  const client = useQueryClient();
  return useMutation({
    mutationFn: (id: string) => api.post<Notification>(`/v1/notifications/${id}/lue`),
    onSuccess: () => client.invalidateQueries({ queryKey: ['notifications'] }),
  });
}

export function useToutLire() {
  const client = useQueryClient();
  return useMutation({
    mutationFn: () => api.post<{ marquees: number }>('/v1/notifications/tout-lire'),
    onSuccess: () => client.invalidateQueries({ queryKey: ['notifications'] }),
  });
}

export function useRecherche(q: string, siteId: string | null) {
  return useQuery({
    queryKey: ['recherche', q, siteId],
    queryFn: ({ signal }) => api.get<Recherche>('/v1/recherche', { q, site_id: siteId }, signal),
    enabled: q.trim().length >= 2,
  });
}
