import type { RouteObject } from 'react-router';
import { Articles } from './pages/Articles';
import { DetailBon } from './pages/DetailBon';
import { DetailTransfert } from './pages/DetailTransfert';
import { EtatStock } from './pages/EtatStock';
import { FicheArticle } from './pages/FicheArticle';
import { ListeBons } from './pages/ListeBons';
import { ListeTransferts } from './pages/ListeTransferts';
import { Lots } from './pages/Lots';
import { Seuils } from './pages/Seuils';
import { Serie } from './pages/Serie';
import { FormulaireMouvement } from './saisie/FormulaireMouvement';

/** Écrans du module Stock (lot W02). */
export const routesStock: RouteObject[] = [
  { path: 'stock', element: <EtatStock /> },
  { path: 'articles', element: <Articles /> },
  { path: 'articles/:id', element: <FicheArticle /> },
  { path: 'stock/bons', element: <ListeBons /> },
  { path: 'stock/bons/:id', element: <DetailBon /> },
  { path: 'stock/entrees', element: <ListeBons typePiece="BE" key="BE" /> },
  { path: 'stock/entrees/nouvelle', element: <FormulaireMouvement mode="entree" key="entree" /> },
  { path: 'stock/sorties', element: <ListeBons typePiece="BS" key="BS" /> },
  { path: 'stock/sorties/nouvelle', element: <FormulaireMouvement mode="sortie" key="sortie" /> },
  { path: 'stock/transferts', element: <ListeTransferts /> },
  { path: 'stock/transferts/nouveau', element: <FormulaireMouvement mode="transfert" key="transfert" /> },
  { path: 'stock/transferts/:id', element: <DetailTransfert /> },
  { path: 'stock/seuils', element: <Seuils /> },
  { path: 'stock/lots', element: <Lots /> },
  { path: 'stock/series/:numero', element: <Serie /> },
];
