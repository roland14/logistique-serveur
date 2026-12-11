import type { Historique } from '../stock/types';

export type StatutDemande = 'SOUMISE' | 'APPROUVEE' | 'REJETEE' | 'CLOTUREE' | 'ANNULEE';

export interface DemandeResume {
  id: string;
  numero: string;
  site_id: string;
  site: string;
  direction_id: string;
  direction: string;
  direction_code: string;
  demandeur: string;
  service: string | null;
  objet: string;
  priorite: 'NORMALE' | 'URGENTE';
  date_demande: string;
  date_souhaitee: string | null;
  canal: 'MAGASIN' | 'DIRECTION';
  statut: StatutDemande;
  libelle_statut: string;
  avancement: 'NON_SERVIE' | 'PARTIELLE' | 'SERVIE' | null;
  libelle_avancement: string | null;
  nb_lignes: number;
  saisie_par: string;
  saisie_par_id: string;
}

export interface LigneDemande {
  id: string;
  ligne: number;
  article_id: string;
  reference: string;
  designation: string;
  mode_suivi: 'AUCUN' | 'SERIE' | 'LOT';
  unite: string;
  quantite_demandee: number;
  quantite_approuvee: number | null;
  quantite_servie: number;
  reste_a_servir: number | null;
  disponible_magasin: number;
  commentaire: string | null;
}

export interface Demande extends DemandeResume {
  commentaire: string | null;
  traitee_par: string | null;
  traitee_le: string | null;
  commentaire_traitement: string | null;
  cloturee_par: string | null;
  motif_cloture: string | null;
  lignes: LigneDemande[];
  bons_de_sortie: Array<{ piece_id: string; numero: string; date: string; statut: string }>;
  historique: Historique[];
}
