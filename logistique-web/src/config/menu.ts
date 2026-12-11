import {
  IconAlertTriangle,
  IconArrowsExchange,
  IconBell,
  IconBox,
  IconBuildingWarehouse,
  IconCalendarEvent,
  IconCalendarTime,
  IconCar,
  IconChartBar,
  IconClipboardCheck,
  IconClipboardList,
  IconFileInvoice,
  IconGasStation,
  IconHome,
  IconListDetails,
  IconMapPin,
  IconPackageExport,
  IconPackageImport,
  IconReceiptRefund,
  IconRouter,
  IconShieldLock,
  IconShoppingCart,
  IconTruckDelivery,
  IconUsers,
  IconFileCertificate,
  IconHistory,
  IconAdjustmentsHorizontal,
  type Icon,
} from '@tabler/icons-react';

/**
 * Menu unique de l'application : chacun ne voit que les entrées pour lesquelles il a au moins une des permissions.
 * permissions vide = visible par tout utilisateur connecté.
 * lot : lot web qui apporte l'écran (tant qu'il n'est pas livré, l'entrée ouvre une page « bientôt disponible »).
 */
export interface EntreeMenu {
  libelle: string;
  chemin: string;
  icone: Icon;
  permissions: string[];
  lot: string;
}

export interface SectionMenu {
  titre: string;
  entrees: EntreeMenu[];
}

export const MENU: SectionMenu[] = [
  {
    titre: 'Accueil',
    entrees: [
      { libelle: 'Ma journée', chemin: '/', icone: IconHome, permissions: [], lot: 'W01' },
      { libelle: 'Notifications', chemin: '/notifications', icone: IconBell, permissions: [], lot: 'W01' },
    ],
  },
  {
    titre: 'Stock',
    entrees: [
      { libelle: 'État du stock', chemin: '/stock', icone: IconBuildingWarehouse, permissions: ['stock.consulter'], lot: 'W02' },
      { libelle: 'Articles', chemin: '/articles', icone: IconBox, permissions: ['stock.consulter', 'catalogue.articles.gerer', 'demandes.saisir'], lot: 'W02' },
      { libelle: 'Entrées', chemin: '/stock/entrees', icone: IconPackageImport, permissions: ['stock.entree.saisir'], lot: 'W02' },
      { libelle: 'Sorties', chemin: '/stock/sorties', icone: IconPackageExport, permissions: ['stock.sortie.saisir'], lot: 'W02' },
      { libelle: 'Transferts', chemin: '/stock/transferts', icone: IconArrowsExchange, permissions: ['stock.transfert.expedier', 'stock.transfert.recevoir'], lot: 'W02' },
      { libelle: 'Bons', chemin: '/stock/bons', icone: IconListDetails, permissions: ['stock.consulter'], lot: 'W02' },
      { libelle: 'Seuils', chemin: '/stock/seuils', icone: IconAdjustmentsHorizontal, permissions: ['stock.seuils.gerer', 'stock.consulter'], lot: 'W02' },
      { libelle: 'Lots et péremptions', chemin: '/stock/lots', icone: IconCalendarTime, permissions: ['stock.consulter'], lot: 'W02' },
      { libelle: 'Inventaires', chemin: '/inventaires', icone: IconClipboardCheck, permissions: ['stock.inventaire.compter', 'stock.inventaire.gerer', 'stock.inventaire.valider'], lot: 'W05' },
    ],
  },
  {
    titre: 'Demandes',
    entrees: [
      { libelle: 'Demandes de matériel', chemin: '/demandes', icone: IconClipboardList, permissions: ['demandes.consulter', 'demandes.saisir', 'demandes.approuver'], lot: 'W03' },
    ],
  },
  {
    titre: 'Achats',
    entrees: [
      { libelle: "Demandes d'achat", chemin: '/achats/demandes', icone: IconShoppingCart, permissions: ['achats.da.saisir', 'achats.da.approuver', 'achats.consulter'], lot: 'W04' },
      { libelle: 'Bons de commande', chemin: '/achats/commandes', icone: IconFileInvoice, permissions: ['achats.consulter', 'achats.commandes.saisir'], lot: 'W04' },
      { libelle: 'Fournisseurs', chemin: '/achats/fournisseurs', icone: IconUsers, permissions: ['achats.consulter', 'achats.fournisseurs.gerer'], lot: 'W04' },
      { libelle: 'Retours fournisseur', chemin: '/achats/retours', icone: IconReceiptRefund, permissions: ['achats.retours.saisir'], lot: 'W04' },
    ],
  },
  {
    titre: 'Parc automobile',
    entrees: [
      { libelle: 'Véhicules', chemin: '/parc/vehicules', icone: IconCar, permissions: ['parc.consulter'], lot: 'W06' },
      { libelle: 'Réservations', chemin: '/parc/reservations', icone: IconCalendarEvent, permissions: ['parc.reservations.demander', 'parc.reservations.gerer'], lot: 'W06' },
      { libelle: 'Missions et carburant', chemin: '/parc/missions', icone: IconGasStation, permissions: ['parc.missions.saisir', 'parc.consulter'], lot: 'W06' },
      { libelle: 'Sinistres', chemin: '/parc/sinistres', icone: IconAlertTriangle, permissions: ['parc.sinistres.gerer'], lot: 'W06' },
    ],
  },
  {
    titre: 'Transport et équipements',
    entrees: [
      { libelle: 'Expéditions', chemin: '/transport', icone: IconTruckDelivery, permissions: ['transport.consulter', 'transport.gerer'], lot: 'W07' },
      { libelle: 'Équipements installés', chemin: '/equipements', icone: IconRouter, permissions: ['equipements.consulter'], lot: 'W07' },
      { libelle: 'Contrats et garanties', chemin: '/equipements/contrats', icone: IconFileCertificate, permissions: ['equipements.contrats.gerer', 'equipements.garanties.gerer'], lot: 'W07' },
    ],
  },
  {
    titre: 'Analyses',
    entrees: [{ libelle: 'Tableaux de bord', chemin: '/analyses', icone: IconChartBar, permissions: ['analyses.consulter'], lot: 'W08' }],
  },
  {
    titre: 'Administration',
    entrees: [
      { libelle: 'Comptes', chemin: '/admin/utilisateurs', icone: IconUsers, permissions: ['admin.utilisateurs.gerer', 'admin.affectations.gerer'], lot: 'W09' },
      { libelle: 'Rôles et droits', chemin: '/admin/roles', icone: IconShieldLock, permissions: ['admin.roles.gerer'], lot: 'W09' },
      { libelle: 'Sites et directions', chemin: '/admin/sites', icone: IconMapPin, permissions: ['referentiels.sites.gerer', 'referentiels.directions.gerer'], lot: 'W09' },
      { libelle: 'Journal', chemin: '/admin/journal', icone: IconHistory, permissions: ['admin.journal.consulter'], lot: 'W09' },
    ],
  },
];

/** Écrans à venir : préfixe d'adresse -> lot et nom du module, pour la page « bientôt disponible ». */
export const LOTS: Array<{ prefixe: string; lot: string; module: string }> = [
  { prefixe: '/inventaires', lot: 'W05', module: 'Inventaires sur tablette' },
  { prefixe: '/stock', lot: 'W02', module: 'Stock' },
  { prefixe: '/articles', lot: 'W02', module: 'Stock' },
  { prefixe: '/demandes', lot: 'W03', module: 'Demandes de matériel' },
  { prefixe: '/achats', lot: 'W04', module: 'Achats' },
  { prefixe: '/parc', lot: 'W06', module: 'Parc automobile' },
  { prefixe: '/transport', lot: 'W07', module: 'Transport et équipements' },
  { prefixe: '/equipements', lot: 'W07', module: 'Transport et équipements' },
  { prefixe: '/analyses', lot: 'W08', module: 'Analyses' },
  { prefixe: '/admin', lot: 'W09', module: 'Administration' },
];

/** Adresse de la fiche liée à une notification (entite, entite_id). */
export function lienEntite(entite: string | null, id: string | null): string | null {
  if (!entite || !id) return null;
  const chemins: Record<string, string> = {
    commande: '/achats/commandes/',
    demande_achat: '/achats/demandes/',
    retour: '/achats/retours/',
    demande: '/demandes/',
    transfert: '/stock/transferts/',
    piece: '/stock/bons/',
    inventaire: '/inventaires/',
    vehicule: '/parc/vehicules/',
    sinistre: '/parc/sinistres/',
    reservation: '/parc/reservations/',
    contrat: '/equipements/contrats/',
    expedition: '/transport/',
    article: '/articles/',
  };
  return chemins[entite] ? chemins[entite] + id : null;
}
