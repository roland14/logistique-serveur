import {
  IconArrowsExchange,
  IconCalendarPlus,
  IconClipboardCheck,
  IconClipboardPlus,
  IconPackageExport,
  IconPackageImport,
  IconShoppingCartPlus,
  type Icon,
} from '@tabler/icons-react';

/** Actions rapides de l'accueil, selon les droits (les plus fréquentes d'abord). */
export interface ActionRapide {
  libelle: string;
  chemin: string;
  icone: Icon;
  permission: string;
}

export const ACTIONS_RAPIDES: ActionRapide[] = [
  { libelle: 'Nouvelle sortie', chemin: '/stock/sorties/nouvelle', icone: IconPackageExport, permission: 'stock.sortie.saisir' },
  { libelle: 'Nouvelle entrée', chemin: '/stock/entrees/nouvelle', icone: IconPackageImport, permission: 'stock.entree.saisir' },
  { libelle: 'Expédier un transfert', chemin: '/stock/transferts/nouveau', icone: IconArrowsExchange, permission: 'stock.transfert.expedier' },
  { libelle: 'Compter un inventaire', chemin: '/inventaires', icone: IconClipboardCheck, permission: 'stock.inventaire.compter' },
  { libelle: 'Demander du matériel', chemin: '/demandes/nouvelle', icone: IconClipboardPlus, permission: 'demandes.saisir' },
  { libelle: "Demande d'achat", chemin: '/achats/demandes/nouvelle', icone: IconShoppingCartPlus, permission: 'achats.da.saisir' },
  { libelle: 'Réserver un véhicule', chemin: '/parc/reservations/nouvelle', icone: IconCalendarPlus, permission: 'parc.reservations.demander' },
];
