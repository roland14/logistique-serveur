import { Box, Divider, NavLink, ScrollArea, Stack, Text } from '@mantine/core';
import { Link, useLocation } from 'react-router';
import { useMoi } from '@/auth/AuthProvider';
import { peutUne } from '@/auth/droits';
import { MENU } from '@/config/menu';
import { Logo } from './Logo';

/** Menu de gauche : seules les entrées autorisées ; une section vide disparaît. */
export function BarreLaterale({ surNavigation }: { surNavigation?: () => void }) {
  const moi = useMoi();
  const { pathname } = useLocation();
  const sections = MENU.map((s) => ({ ...s, entrees: s.entrees.filter((e) => peutUne(moi, e.permissions)) })).filter(
    (s) => s.entrees.length > 0,
  );
  const actif = (chemin: string) => (chemin === '/' ? pathname === '/' : pathname === chemin || pathname.startsWith(`${chemin}/`));
  // L'entrée la plus précise gagne (/equipements/contrats plutôt que /equipements)
  const meilleur = sections
    .flatMap((s) => s.entrees.map((e) => e.chemin))
    .filter(actif)
    .sort((a, b) => b.length - a.length)[0];

  return (
    <Stack h="100%" gap={0}>
      <Box py={32} px="xl" ta="center" visibleFrom="md">
        <Logo />
      </Box>
      <Divider color="var(--bordure)" mb="md" visibleFrom="md" />
      <ScrollArea flex={1} type="hover" scrollbarSize={6}>
        <Stack gap={0} pb="lg">
          {sections.map((s) => (
            <Box key={s.titre} mb="xs">
              <Text size="xs" fw={700} tt="uppercase" c="var(--texte-doux)" px={28} pt="sm" pb={4} style={{ letterSpacing: '0.06em' }}>
                {s.titre}
              </Text>
              {s.entrees.map((e) => (
                <NavLink
                  key={e.chemin}
                  component={Link}
                  to={e.chemin}
                  label={e.libelle}
                  leftSection={<e.icone size={20} stroke={1.8} />}
                  active={e.chemin === meilleur}
                  className="lien-menu"
                  onClick={surNavigation}
                />
              ))}
            </Box>
          ))}
        </Stack>
      </ScrollArea>
    </Stack>
  );
}
