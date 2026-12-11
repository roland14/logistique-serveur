import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api } from '@/api/client';
import type { Page, SiteCourt } from '@/api/types';
import type {
  ArticleComplet,
  ArticleResume,
  Bon,
  BonResume,
  Conditionnement,
  Direction,
  Disponible,
  Emplacement,
  Famille,
  FicheStock,
  LigneEtat,
  LigneLot,
  LigneSeuil,
  StockEmplacement,
  TraceSerie,
  Transfert,
  TransfertResume,
  Valorisation,
} from './types';

type Filtres = Record<string, string | number | boolean | null | undefined>;

// ------------------------------------------------------------------ référentiels
export const useFamilles = () =>
  useQuery({ queryKey: ['familles'], queryFn: () => api.get<Famille[]>('/v1/catalogue/familles'), staleTime: 10 * 60_000 });

export const useDirections = () =>
  useQuery({ queryKey: ['directions'], queryFn: () => api.get<Direction[]>('/v1/directions'), staleTime: 10 * 60_000 });

export const useDestinations = (actif = true) =>
  useQuery({ queryKey: ['destinations'], queryFn: () => api.get<SiteCourt[]>('/v1/stock/destinations'), staleTime: 10 * 60_000, enabled: actif });

export const useEmplacements = (siteId: string | null, actif = true) =>
  useQuery({
    queryKey: ['emplacements', siteId],
    queryFn: () => api.get<Emplacement[]>(`/v1/stock/sites/${siteId}/emplacements`, { actifs_seulement: true }),
    enabled: !!siteId && actif,
    staleTime: 5 * 60_000,
    retry: false,
  });

// ------------------------------------------------------------------ catalogue
export const useArticles = (f: Filtres) =>
  useQuery({
    queryKey: ['articles', f],
    queryFn: ({ signal }) => api.get<Page<ArticleResume>>('/v1/catalogue/articles', f, signal),
    placeholderData: keepPreviousData,
  });

export const useArticle = (id: string | undefined) =>
  useQuery({ queryKey: ['article', id], queryFn: () => api.get<ArticleComplet>(`/v1/catalogue/articles/${id}`), enabled: !!id });

export const useConditionnements = (articleId: string | null) =>
  useQuery({
    queryKey: ['conditionnements', articleId],
    queryFn: () => api.get<Conditionnement[]>(`/v1/catalogue/articles/${articleId}/conditionnements`, { actifs_seulement: true }),
    enabled: !!articleId,
    staleTime: 5 * 60_000,
  });

// ------------------------------------------------------------------ stock
export const useEtatStock = (f: Filtres) =>
  useQuery({
    queryKey: ['stock', 'etat', f],
    queryFn: ({ signal }) => api.get<Page<LigneEtat>>('/v1/stock/etat', f, signal),
    placeholderData: keepPreviousData,
  });

export const useValorisation = (siteId: string | null) =>
  useQuery({ queryKey: ['stock', 'valorisation', siteId], queryFn: () => api.get<Valorisation>('/v1/stock/valorisation', { site_id: siteId }) });

export const useDisponible = (articleId: string | null | undefined, siteId?: string | null) =>
  useQuery({
    queryKey: ['stock', 'disponible', articleId, siteId ?? null],
    queryFn: () => api.get<Disponible>('/v1/stock/disponible', { article_id: articleId, site_id: siteId }),
    enabled: !!articleId,
    retry: false,
  });

export const useStockParEmplacement = (articleId: string | undefined, siteId: string | null) =>
  useQuery({
    queryKey: ['stock', 'emplacements', articleId, siteId],
    queryFn: () => api.get<StockEmplacement[]>(`/v1/stock/articles/${articleId}/emplacements`, { site_id: siteId }),
    enabled: !!articleId && !!siteId,
  });

export const useFicheStock = (articleId: string | undefined, siteId: string | null, du: string | null, au: string | null) =>
  useQuery({
    queryKey: ['stock', 'fiche', articleId, siteId, du, au],
    queryFn: () => api.get<FicheStock>(`/v1/stock/articles/${articleId}/fiche`, { site_id: siteId, du, au }),
    enabled: !!articleId && !!siteId,
  });

export const useBons = (f: Filtres) =>
  useQuery({
    queryKey: ['stock', 'bons', f],
    queryFn: ({ signal }) => api.get<Page<BonResume>>('/v1/stock/bons', f, signal),
    placeholderData: keepPreviousData,
  });

export const useBon = (id: string | undefined) =>
  useQuery({ queryKey: ['stock', 'bon', id], queryFn: () => api.get<Bon>(`/v1/stock/bons/${id}`), enabled: !!id });

export const useTransferts = (f: Filtres) =>
  useQuery({
    queryKey: ['stock', 'transferts', f],
    queryFn: ({ signal }) => api.get<Page<TransfertResume>>('/v1/stock/transferts', f, signal),
    placeholderData: keepPreviousData,
  });

export const useTransfert = (id: string | undefined) =>
  useQuery({ queryKey: ['stock', 'transfert', id], queryFn: () => api.get<Transfert>(`/v1/stock/transferts/${id}`), enabled: !!id });

export const useSeuils = (siteId: string | null, sousMinimum: boolean) =>
  useQuery({
    queryKey: ['stock', 'seuils', siteId, sousMinimum],
    queryFn: () => api.get<LigneSeuil[]>('/v1/stock/seuils', { site_id: siteId, sous_minimum: sousMinimum || undefined }),
    enabled: !!siteId,
  });

export const useLots = (f: Filtres) =>
  useQuery({ queryKey: ['stock', 'lots', f], queryFn: () => api.get<LigneLot[]>('/v1/stock/lots', f) });

export const useTraceSerie = (numero: string | undefined) =>
  useQuery({
    queryKey: ['stock', 'serie', numero],
    queryFn: () => api.get<TraceSerie[]>(`/v1/stock/series/trace/${encodeURIComponent(numero ?? '')}`),
    enabled: !!numero,
  });

/** Après une saisie : tout ce qui montre du stock est à recharger. */
export function useRafraichirStock() {
  const client = useQueryClient();
  return () => {
    void client.invalidateQueries({ queryKey: ['stock'] });
    void client.invalidateQueries({ queryKey: ['accueil'] });
  };
}

export function useAnnulerBon(id: string) {
  const rafraichir = useRafraichirStock();
  return useMutation({
    mutationFn: (motif: string) => api.post<Bon>(`/v1/stock/bons/${id}/annuler`, { motif }),
    onSuccess: rafraichir,
  });
}
