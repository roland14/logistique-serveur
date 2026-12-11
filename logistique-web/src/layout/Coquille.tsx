import { AppShell, Box, Burger, Group, Indicator, Paper } from '@mantine/core';
import { useDisclosure, useMediaQuery } from '@mantine/hooks';
import { IconBell, IconHome, IconMenu2, IconScan, IconSearch } from '@tabler/icons-react';
import { useCallback, useState } from 'react';
import { NavLink, Outlet } from 'react-router';
import { useCompteurNotifications } from '@/api/requetes';
import { ScanCamera } from '@/scan/ScanCamera';
import { useGestionnaireEcran } from '@/scan/ScanContexte';
import { useDouchette } from '@/scan/useDouchette';
import { useOuvrirCode } from '@/scan/useOuvrirCode';
import { BarreLaterale } from './BarreLaterale';
import { BarreRecherche } from './BarreRecherche';
import { ChoixSite } from './ChoixSite';
import { Cloche } from './Cloche';
import { Logo } from './Logo';
import { MenuUtilisateur } from './MenuUtilisateur';

/**
 * Cadre commun à tous les écrans.
 *  - PC et tablette en paysage : menu à gauche, barre du haut avec recherche, site, notifications, compte.
 *  - Téléphone : barre du haut réduite, barre du bas (Accueil, Rechercher, Scanner, Notifications, Menu).
 */
export function Coquille() {
  const [menuOuvert, menu] = useDisclosure(false);
  const [camera, setCamera] = useState(false);
  const telephone = useMediaQuery('(max-width: 62em)');
  const ouvrirCode = useOuvrirCode();
  const compteur = useCompteurNotifications();
  const ecran = useGestionnaireEcran();

  // Un écran de saisie qui attend des codes les reçoit ; sinon, recherche universelle.
  const surScan = useCallback(
    (code: string) => {
      setCamera(false);
      if (ecran.current) ecran.current(code);
      else void ouvrirCode(code);
    },
    [ouvrirCode, ecran],
  );
  // La douchette marche partout dans l'application, sans cliquer dans la recherche.
  useDouchette(surScan, !camera);

  return (
    <AppShell
      layout="alt"
      header={{ height: { base: 64, md: 84 } }}
      navbar={{ width: 290, breakpoint: 'md', collapsed: { mobile: !menuOuvert } }}
      padding={{ base: 'md', md: 'xl' }}
    >
      <AppShell.Header className="entete" withBorder={false}>
        <Group h="100%" px={{ base: 'md', md: 'xl' }} justify="space-between" wrap="nowrap">
          <Group gap="sm" wrap="nowrap">
            <Burger opened={menuOuvert} onClick={menu.toggle} hiddenFrom="md" size="sm" aria-label="Menu" />
            <Box hiddenFrom="md">
              <Logo taille={18} />
            </Box>
          </Group>

          {telephone ? (
            <Group gap="xs" wrap="nowrap">
              <Cloche />
              <MenuUtilisateur />
            </Group>
          ) : (
            <Paper shadow="sm" radius={30} p={8} ml="auto">
              <Group gap="sm" wrap="nowrap">
                <BarreRecherche ouvrirCamera={() => setCamera(true)} largeur={280} />
                <ChoixSite />
                <Cloche />
                <MenuUtilisateur />
              </Group>
            </Paper>
          )}
        </Group>
      </AppShell.Header>

      <AppShell.Navbar withBorder={false} style={{ background: 'var(--carte)' }}>
        <BarreLaterale surNavigation={menu.close} />
      </AppShell.Navbar>

      <AppShell.Main>
        {telephone && (
          <Box mb="md">
            <ChoixSite largeur="100%" />
          </Box>
        )}
        <Outlet context={{ ouvrirCamera: () => setCamera(true) }} />
        {telephone && <div className="espace-barre-bas" />}
      </AppShell.Main>

      {telephone && (
        <nav className="barre-bas" aria-label="Navigation principale">
          <NavLink to="/" end onClick={menu.close}>
            <IconHome size={22} />
            Accueil
          </NavLink>
          <NavLink to="/recherche" onClick={menu.close}>
            <IconSearch size={22} />
            Rechercher
          </NavLink>
          <button type="button" className="bouton-scan" onClick={() => setCamera(true)} aria-label="Scanner un code">
            <span className="rond">
              <IconScan size={26} />
            </span>
          </button>
          <NavLink to="/notifications" onClick={menu.close}>
            <Indicator disabled={!compteur.data?.non_lues} color={compteur.data?.urgentes ? 'red' : 'marque'} size={9} offset={2}>
              <IconBell size={22} />
            </Indicator>
            Notifications
          </NavLink>
          <button type="button" onClick={menu.toggle} aria-label="Ouvrir le menu">
            <IconMenu2 size={22} />
            Menu
          </button>
        </nav>
      )}

      <ScanCamera ouvert={camera} fermer={() => setCamera(false)} surCode={surScan} />
    </AppShell>
  );
}

/** Pour les écrans qui veulent ouvrir le scanner (ex. page Recherche). */
export interface ContexteCoquille {
  ouvrirCamera: () => void;
}
