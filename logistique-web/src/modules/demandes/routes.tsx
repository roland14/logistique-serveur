import type { RouteObject } from 'react-router';
import { DetailDemande } from './pages/DetailDemande';
import { ListeDemandes } from './pages/ListeDemandes';
import { NouvelleDemande } from './pages/NouvelleDemande';

/** Écrans du module Demandes de matériel (lot W03). */
export const routesDemandes: RouteObject[] = [
  { path: 'demandes', element: <ListeDemandes /> },
  { path: 'demandes/nouvelle', element: <NouvelleDemande /> },
  { path: 'demandes/:id', element: <DetailDemande /> },
];
