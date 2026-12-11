// Formes des réponses de l'API Laravel (/v1). Les noms suivent exactement le JSON renvoyé.

export interface Paire {
  jeton_acces: string;
  jeton_renouvellement: string;
  type_jeton: string;
  expire_dans: number; // secondes
  doit_changer_mdp: boolean;
}

export interface Utilisateur {
  id: string;
  identifiant: string;
  nom_complet: string;
  email: string | null;
  telephone: string | null;
  fonction: string | null;
  actif: boolean;
  doit_changer_mdp: boolean;
  derniere_connexion: string | null;
}

export interface SiteCourt {
  id: string;
  code: string;
  nom: string;
}

export interface Affectation {
  id: string;
  role_code: string;
  role_nom: string;
  tous_sites: boolean;
  sites: SiteCourt[];
  date_debut: string;
  date_fin: string | null;
  en_cours: boolean;
  motif: string | null;
}

/** Permission -> liste d'identifiants de sites, ou '*' pour tous les sites. */
export type Permissions = Record<string, string[] | '*'>;

export interface Moi {
  utilisateur: Utilisateur;
  affectations: Affectation[];
  permissions: Permissions;
  sites: SiteCourt[];
  tous_sites: boolean;
}

export type NiveauCarte = 'rien' | 'a_faire' | 'urgent';

export interface CarteAFaire {
  code: string;
  libelle: string;
  nombre: number;
  dont_urgents: number;
  niveau: NiveauCarte;
  lien: string;
}

export interface AlerteAccueil {
  code: string;
  niveau: 'info' | 'attention' | 'urgent';
  titre: string;
  detail: string;
  lien: string;
}

export interface Accueil {
  date: string;
  site_id: string | null;
  a_faire: CarteAFaire[];
  alertes: AlerteAccueil[];
}

export interface ResultatRecherche {
  type: 'article' | 'serie' | 'bon' | 'transfert' | 'demande' | 'commande' | 'demande_achat' | 'vehicule';
  id: string;
  titre: string;
  detail: string;
  lien: string;
}

export interface Recherche {
  q: string;
  exact: boolean;
  resultats: ResultatRecherche[];
}

export interface Notification {
  id: string;
  type: string;
  niveau: 'INFO' | 'ALERTE' | 'URGENT';
  titre: string;
  message: string | null;
  entite: string | null;
  entite_id: string | null;
  site_id: string | null;
  site: string | null;
  cree_le: string;
  lue: boolean;
  lue_le: string | null;
}

export interface Page<T> {
  elements: T[];
  total: number;
  page: number;
  taille: number;
}

export interface CompteurNotifications {
  non_lues: number;
  urgentes: number;
}
