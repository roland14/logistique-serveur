import { Box, Button, Card, Center, Stack, Text, ThemeIcon, Title } from '@mantine/core';
import { IconHammer, IconSearchOff } from '@tabler/icons-react';
import { Link, useLocation } from 'react-router';
import { LOTS } from '@/config/menu';

/** Adresse d'un écran pas encore livré : on dit dans quel lot il arrive. Sinon : page introuvable. */
export function AVenir() {
  const { pathname } = useLocation();
  const lot = LOTS.find((l) => pathname === l.prefixe || pathname.startsWith(`${l.prefixe}/`));

  return (
    <Center py={60}>
      <Card maw={520} w="100%" p="xl">
        <Stack align="center" ta="center" gap="sm">
          <ThemeIcon size={72} radius="xl" variant="light">
            {lot ? <IconHammer size={36} /> : <IconSearchOff size={36} />}
          </ThemeIcon>
          <Title order={2} c="var(--texte)">
            {lot ? 'Bientôt disponible' : 'Page introuvable'}
          </Title>
          <Text c="dimmed">
            {lot ? (
              <>
                Cet écran fait partie du module <b>{lot.module}</b>, livré avec le lot <b>{lot.lot}</b>.
              </>
            ) : (
              "Cette adresse ne correspond à aucun écran de l'application."
            )}
          </Text>
          <Box>
            <Text size="xs" c="var(--texte-doux)" mb="md" ff="monospace">
              {pathname}
            </Text>
            <Button component={Link} to="/">
              Retour à l'accueil
            </Button>
          </Box>
        </Stack>
      </Card>
    </Center>
  );
}
