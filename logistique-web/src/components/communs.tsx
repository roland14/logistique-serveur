import { Alert, Anchor, Box, Breadcrumbs, Button, Card, Center, Group, Loader, Stack, Text, Title } from '@mantine/core';
import { IconAlertCircle, IconMoodEmpty } from '@tabler/icons-react';
import type { ReactNode } from 'react';
import { Link } from 'react-router';
import { messageErreur } from '@/api/client';

/** Titre de page façon Horizon : petit fil d'Ariane gris au-dessus d'un grand titre. */
export function EnTetePage({ titre, fil = [], actions }: { titre: string; fil?: Array<{ libelle: string; lien?: string }>; actions?: ReactNode }) {
  return (
    <Group justify="space-between" align="flex-end" mb="lg" wrap="wrap" gap="sm">
      <Box>
        <Breadcrumbs separator="/" separatorMargin={6} mb={4}>
          {[{ libelle: 'Pages', lien: '/' }, ...fil].map((f) =>
            f.lien ? (
              <Anchor key={f.libelle} component={Link} to={f.lien} size="sm" c="var(--texte-doux)">
                {f.libelle}
              </Anchor>
            ) : (
              <Text key={f.libelle} size="sm" c="var(--texte-doux)">
                {f.libelle}
              </Text>
            ),
          )}
        </Breadcrumbs>
        <Title order={1} fz={{ base: 26, sm: 34 }} className="titre-page">
          {titre}
        </Title>
      </Box>
      {actions}
    </Group>
  );
}

export function Chargement({ texte = 'Chargement…' }: { texte?: string }) {
  return (
    <Center py="xl">
      <Group gap="sm">
        <Loader size="sm" />
        <Text c="dimmed">{texte}</Text>
      </Group>
    </Center>
  );
}

export function ErreurChargement({ erreur, reessayer }: { erreur: unknown; reessayer?: () => void }) {
  return (
    <Alert color="red" icon={<IconAlertCircle />} radius="lg" title="Chargement impossible">
      <Stack gap="xs" align="flex-start">
        <Text size="sm">{messageErreur(erreur)}</Text>
        {reessayer && (
          <Button size="xs" variant="light" color="red" onClick={reessayer}>
            Réessayer
          </Button>
        )}
      </Stack>
    </Alert>
  );
}

export function EtatVide({ titre, texte, icone }: { titre: string; texte?: string; icone?: ReactNode }) {
  return (
    <Card>
      <Stack align="center" gap={6} py="lg">
        <Box c="var(--texte-doux)">{icone ?? <IconMoodEmpty size={40} stroke={1.5} />}</Box>
        <Text fw={700} c="var(--texte)">
          {titre}
        </Text>
        {texte && (
          <Text size="sm" c="dimmed" ta="center" maw={420}>
            {texte}
          </Text>
        )}
      </Stack>
    </Card>
  );
}

/** Carte de chiffre façon Horizon (« mini statistics ») : pastille ronde, libellé gris, grand nombre. */
export function CarteChiffre({
  icone,
  libelle,
  valeur,
  pied,
  onClick,
  degrade = false,
}: {
  icone: ReactNode;
  libelle: string;
  valeur: ReactNode;
  pied?: ReactNode;
  onClick?: () => void;
  degrade?: boolean;
}) {
  return (
    <Card
      padding="md"
      className={onClick ? 'carte-cliquable' : undefined}
      onClick={onClick}
      role={onClick ? 'button' : undefined}
      tabIndex={onClick ? 0 : undefined}
      onKeyDown={onClick ? (e) => (e.key === 'Enter' || e.key === ' ') && onClick() : undefined}
    >
      <Group wrap="nowrap" gap="md">
        <div className={degrade ? 'pastille pastille-degrade' : 'pastille'}>{icone}</div>
        <Box miw={0}>
          <Text size="sm" c="var(--texte-doux)" fw={500} lineClamp={2}>
            {libelle}
          </Text>
          <Text fz={24} fw={700} c="var(--texte)" lh={1.2}>
            {valeur}
          </Text>
          {pied}
        </Box>
      </Group>
    </Card>
  );
}
