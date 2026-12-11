// Réponses de l'API du stock et du catalogue (mêmes noms que le JSON).

export interface UniteCourte {
  id: string;
  code: string;
  decimales: number;
}

export interface ArticleResume {
  id: string;
  reference: string;
  designation: string;
  unite: UniteCourte;
  famille: { id: string; code: string; nom: string } | null;
  type_article: string;
  mode_suivi: 'AUCUN' | 'SERIE' | 'LOT';
  actif: boolean;
}

export interface Conditionnement {
  id: string;
  article_id: string;
  code: string;
  libelle: string | null;
  quantite: number;
  unite: string | null;
  texte: string;
  code_barres: string | null;
  code_etiquette: string;
  par_defaut: boolean;
  actif: boolean;
}

export interface ArticleComplet extends ArticleResume {
  description: string | null;
  perissable: boolean;
  code_barres: string | null;
  marque: string | null;
  modele: string | null;
  reference_fabricant: string | null;
  codes: Array<{ id: string; code: string; origine: string; commentaire: string | null }>;
  conditionnements: Conditionnement[];
}

export interface LectureCode {
  article: ArticleComplet;
  code_lu: string;
  correspondance: string;
  conditionnement: Conditionnement | null;
  quantite: number;
}

export interface LigneEtat {
  site_id: string;
  site: string;
  article_id: string;
  reference: string;
  designation: string;
  unite: string;
  famille: string | null;
  quantite: number;
  quarantaine: number;
  reserve: number;
  disponible: number;
  cump: number;
  valeur: number;
}

export interface Disponible {
  article_id: string;
  reference: string;
  designation: string;
  unite: string;
  conditionnements: Conditionnement[];
  total_disponible: number;
  sites: Array<{
    site_id: string;
    site: string;
    quantite: number;
    quarantaine: number;
    reserve: number;
    disponible: number;
    disponible_en_conditionnements: string | null;
    en_transit: number;
  }>;
}

export interface Emplacement {
  id: string;
  site_id: string;
  code: string;
  libelle: string | null;
  type_emplacement: 'STOCKAGE' | 'QUARANTAINE' | 'RECEPTION' | 'EXPEDITION';
  ordre_prelevement: number;
  actif: boolean;
}

export interface StockEmplacement {
  emplacement_id: string;
  emplacement: string;
  type_emplacement: string;
  lot: string | null;
  date_peremption: string | null;
  quantite: number;
  series: string[];
}

export interface FicheStock {
  article_id: string;
  reference: string;
  designation: string;
  unite: string;
  site: string;
  solde_initial: number;
  total_entrees: number;
  total_sorties: number;
  solde_final: number;
  lignes: Array<{
    date: string;
    piece_id: string;
    numero: string;
    type_piece: string;
    nature: string;
    tiers: string | null;
    emplacement: string;
    lot: string | null;
    entree: number | null;
    sortie: number | null;
    solde: number;
    cout_unitaire: number | null;
    valeur: number | null;
  }>;
}

export interface Valorisation {
  devise: string;
  total: number;
  sites: Array<{ site_id: string; site: string; nom: string; nb_articles: number; valeur: number }>;
  familles: Array<{ famille_id: string | null; famille: string; nb_articles: number; valeur: number }>;
}

export interface BonResume {
  id: string;
  numero: string;
  type_piece: string;
  nature: string;
  libelle_nature: string;
  site_id: string;
  site: string;
  date_piece: string;
  statut: 'VALIDE' | 'ANNULE';
  nb_lignes: number;
  fournisseur: string | null;
  numero_bl: string | null;
  demandeur: string | null;
  beneficiaire: string | null;
  direction: string | null;
  projet: string | null;
  cree_par: string;
  cree_le: string;
}

export interface Historique {
  horodatage: string;
  action: string;
  par: string | null;
  details: unknown;
  adresse_ip: string | null;
}

export interface Bon extends BonResume {
  direction_id: string | null;
  reference_externe: string | null;
  commentaire: string | null;
  piece_origine: string | null;
  annulee_par: string | null;
  motif: string | null;
  motif_annulation: string | null;
  lignes: Array<{
    ligne: number;
    article_id: string;
    reference: string;
    designation: string;
    unite: string;
    emplacement_id: string;
    emplacement: string;
    sens: number;
    quantite: number;
    lot: string | null;
    date_peremption: string | null;
    cout_unitaire: number | null;
    valeur: number | null;
    series: string[];
  }>;
  historique: Historique[];
}

export type StatutTransfert = 'EN_TRANSIT' | 'RECU' | 'RECU_AVEC_ECART' | 'ANNULE';

export interface TransfertResume {
  id: string;
  numero: string;
  statut: StatutTransfert;
  libelle_statut: string;
  site_depart_id: string;
  depart: string;
  site_arrivee_id: string;
  arrivee: string;
  date_expedition: string;
  date_reception: string | null;
  transporteur: string | null;
  vehicule: string | null;
  chauffeur: string | null;
  nb_lignes: number;
}

export interface Transfert extends TransfertResume {
  commentaire: string | null;
  commentaire_reception: string | null;
  motif_annulation: string | null;
  bon_expedition: string | null;
  bon_reception: string | null;
  bon_expedition_id: string | null;
  bon_reception_id: string | null;
  lignes: Array<{
    id: string;
    ligne: number;
    article_id: string;
    reference: string;
    designation: string;
    unite: string;
    quantite_expediee: number;
    quantite_recue: number | null;
    motif_ecart: string | null;
    emplacement_reception: string | null;
    ecart: number | null;
  }>;
  historique: Historique[];
}

export interface LigneSeuil {
  article_id: string;
  reference: string;
  designation: string;
  unite: string;
  minimum: number;
  maximum: number;
  libre: number;
  en_transit: number;
  en_commande: number;
  projete: number;
  rupture: boolean;
  a_commander: boolean;
  quantite_suggeree: number;
}

export interface LigneLot {
  lot_id: string;
  numero: string;
  article_id: string;
  reference: string;
  designation: string;
  site_id: string;
  site: string;
  date_peremption: string | null;
  jours_restants: number | null;
  quantite: number;
}

export interface TraceSerie {
  id: string;
  numero: string;
  article_id: string;
  reference: string;
  designation: string;
  statut: string;
  libelle_statut: string;
  site: string | null;
  emplacement: string | null;
  transfert: string | null;
  historique: Array<{
    date: string;
    piece_id: string;
    bon: string;
    type_piece: string;
    nature: string;
    site: string;
    emplacement: string;
    sens: number;
    tiers: string | null;
  }>;
}

export interface Famille {
  id: string;
  code: string;
  nom: string;
  sous_familles: Famille[];
}

export interface Direction {
  id: string;
  code: string;
  nom: string;
}
