import { Center, Loader } from '@mantine/core';
import { createBrowserRouter, Navigate, Outlet, RouterProvider, useLocation } from 'react-router';
import { useAuth } from '@/auth/AuthProvider';
import { SiteProvider } from '@/auth/SiteProvider';
import { Coquille } from '@/layout/Coquille';
import { Accueil } from '@/pages/Accueil';
import { AVenir } from '@/pages/AVenir';
import { ChangerMotDePasse } from '@/pages/ChangerMotDePasse';
import { Connexion } from '@/pages/Connexion';
import { Notifications } from '@/pages/Notifications';
import { Profil } from '@/pages/Profil';
import { routesDemandes } from '@/modules/demandes/routes';
import { routesStock } from '@/modules/stock/routes';
import { Recherche } from '@/pages/Recherche';
import { ScanFournisseur } from '@/scan/ScanContexte';

/** Écrans réservés aux personnes connectées ; mot de passe provisoire -> d'abord le changer. */
function Protege() {
  const { etat, moi } = useAuth();
  const lieu = useLocation();

  if (etat === 'chargement') {
    return (
      <Center h="100vh">
        <Loader />
      </Center>
    );
  }
  if (etat === 'deconnecte' || !moi) {
    return <Navigate to="/connexion" replace state={{ retour: lieu.pathname + lieu.search }} />;
  }
  if (moi.utilisateur.doit_changer_mdp) {
    return <ChangerMotDePasse />;
  }
  return (
    <SiteProvider>
      <ScanFournisseur>
        <Outlet />
      </ScanFournisseur>
    </SiteProvider>
  );
}

const routeur = createBrowserRouter([
  { path: '/connexion', element: <Connexion /> },
  {
    element: <Protege />,
    children: [
      {
        element: <Coquille />,
        children: [
          { index: true, element: <Accueil /> },
          { path: 'notifications', element: <Notifications /> },
          { path: 'recherche', element: <Recherche /> },
          { path: 'profil', element: <Profil /> },
          { path: 'mot-de-passe', element: <ChangerMotDePasse /> },
          ...routesStock,
          ...routesDemandes,
          // Les écrans des lots W04 à W09 viendront ici ; en attendant, « bientôt disponible ».
          { path: '*', element: <AVenir /> },
        ],
      },
    ],
  },
]);

export function App() {
  return <RouterProvider router={routeur} />;
}
