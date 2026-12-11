import { Anchor, Badge, Box, Button, Card, Grid, Group, SimpleGrid, Skeleton, Stack, Text, Title, UnstyledButton } from '@mantine/core';
import {
  IconAlertTriangle,
  IconArrowsExchange,
  IconBellRinging,
  IconCalendarEvent,
  IconCar,
  IconCircleCheck,
  IconClipboardCheck,
  IconClipboardList,
  IconFileInvoice,
  IconInfoCircle,
  IconPackageImport,
  IconReceiptRefund,
  IconShoppingCart,
  IconUserCheck,
  type Icon,
} from '@tabler/icons-react';
import { Link, useNavigate } from 'react-router';
import { useAccueil, useMarquerLue, useNotifications } from '@/api/requetes';
import type { AlerteAccueil, CarteAFaire, Notification } from '@/api/types';
import { useMoi } from '@/auth/AuthProvider';
import { peut, prenom } from '@/auth/droits';
import { useSite } from '@/auth/SiteProvider';
import { CarteChiffre, ErreurChargement } from '@/components/communs';
import { ACTIONS_RAPIDES } from '@/config/actions';
import { lienEntite } from '@/config/menu';
import { depuis, jourLong, salutation } from '@/dates';

const ICONES: Record<string, Icon> = {
  DEMANDES_A_APPROUVER: IconUserCheck,
  DEMANDES_A_SERVIR: IconClipboardList,
  TRANSFERTS_A_RECEVOIR: IconArrowsExchange,
  INVENTAIRES_EN_COURS: IconClipboardCheck,
  COMMANDES_ATTENDUES: IconPackageImport,
  DA_A_APPROUVER: IconShoppingCart,
  COMMANDES_A_VALIDER: IconFileInvoice,
  RETOURS_EN_ATTENTE: IconReceiptRefund,
  RESERVATIONS_A_TRAITER: IconCalendarEvent,
  SINISTRES_OUVERTS: IconCar,
  MES_DEMANDES: IconClipboardList,
  MES_RESERVATIONS: IconCalendarEvent,
};

const COULEUR_ALERTE: Record<AlerteAccueil['niveau'], string> = { info: 'blue', attention: 'orange', urgent: 'red' };

/** « Ma journée » : actions rapides, ce qui attend la personne, alertes du site, dernières notifications. */
export function Accueil() {
  const moi = useMoi();
  const { siteId, site } = useSite();
  const naviguer = useNavigate();
  const accueil = useAccueil(siteId);
  const actions = ACTIONS_RAPIDES.filter((a) => peut(moi, a.permission, siteId));

  // Ce qui attend en premier : urgent, puis à faire, puis « rien »
  const ordre = { urgent: 0, a_faire: 1, rien: 2 } as const;
  const cartes = [...(accueil.data?.a_faire ?? [])].sort((a, b) => ordre[a.niveau] - ordre[b.niveau]);

  return (
    <Stack gap="xl">
      <Box>
        <Text size="sm" c="var(--texte-doux)" fw={500}>
          {jourLong()}
          {site ? ` · ${site.nom}` : moi.sites.length > 1 ? ' · tous mes sites' : ''}
        </Text>
        <Title order={1} fz={{ base: 26, sm: 34 }} className="titre-page">
          {salutation()}, {prenom(moi.utilisateur.nom_complet)}
        </Title>
      </Box>

      {actions.length > 0 && (
        <SimpleGrid cols={{ base: 2, sm: 3, xl: actions.length <= 6 ? actions.length : 4 }} spacing="md">
          {actions.map((a) => (
            <UnstyledButton key={a.chemin} onClick={() => naviguer(a.chemin)} aria-label={a.libelle}>
              <Card padding="md" className="carte-cliquable" h="100%">
                <Group gap="sm" wrap="nowrap">
                  <div className="pastille pastille-degrade" style={{ width: 44, height: 44, minWidth: 44 }}>
                    <a.icone size={22} />
                  </div>
                  <Text fw={700} c="var(--texte)" size="sm" lh={1.25}>
                    {a.libelle}
                  </Text>
                </Group>
              </Card>
            </UnstyledButton>
          ))}
        </SimpleGrid>
      )}

      <Box>
        <Title order={3} c="var(--texte)" mb="md">
          À faire
        </Title>
        {accueil.isError ? (
          <ErreurChargement erreur={accueil.error} reessayer={() => void accueil.refetch()} />
        ) : accueil.isLoading ? (
          <SimpleGrid cols={{ base: 1, xs: 2, lg: 3, xl: 4 }}>
            {[0, 1, 2].map((i) => (
              <Skeleton key={i} h={96} radius="xl" />
            ))}
          </SimpleGrid>
        ) : cartes.length === 0 ? (
          <Card>
            <Text c="dimmed">Aucune tâche suivie pour votre rôle sur cet écran. Utilisez le menu pour accéder à vos modules.</Text>
          </Card>
        ) : (
          <SimpleGrid cols={{ base: 1, xs: 2, lg: 3, xl: 4 }}>
            {cartes.map((c) => (
              <CarteTache key={c.code} carte={c} ouvrir={() => naviguer(c.lien)} />
            ))}
          </SimpleGrid>
        )}
      </Box>

      <Grid gap="lg">
        <Grid.Col span={{ base: 12, md: 6 }}>
          <Alertes alertes={accueil.data?.alertes ?? []} siteChoisi={siteId !== null} chargement={accueil.isLoading} />
        </Grid.Col>
        <Grid.Col span={{ base: 12, md: 6 }}>
          <DernieresNotifications />
        </Grid.Col>
      </Grid>
    </Stack>
  );
}

function CarteTache({ carte, ouvrir }: { carte: CarteAFaire; ouvrir: () => void }) {
  const Ic = ICONES[carte.code] ?? IconClipboardList;
  return (
    <CarteChiffre
      icone={carte.niveau === 'rien' ? <IconCircleCheck size={28} /> : <Ic size={28} />}
      libelle={carte.libelle}
      valeur={carte.niveau === 'rien' ? <Text span fz={16} fw={600} c="var(--texte-doux)">Rien en attente</Text> : carte.nombre}
      degrade={carte.niveau === 'urgent'}
      onClick={ouvrir}
      pied={
        carte.dont_urgents > 0 ? (
          <Badge color="red" variant="light" mt={4} size="sm" tt="none">
            dont {carte.dont_urgents} {carte.code === 'SINISTRES_OUVERTS' ? 'non déclaré(s)' : carte.code.startsWith('TRANSFERTS') || carte.code.startsWith('COMMANDES') ? 'en retard' : 'urgente(s)'}
          </Badge>
        ) : undefined
      }
    />
  );
}

function Alertes({ alertes, siteChoisi, chargement }: { alertes: AlerteAccueil[]; siteChoisi: boolean; chargement: boolean }) {
  const naviguer = useNavigate();
  return (
    <Card h="100%">
      <Group justify="space-between" mb="md">
        <Title order={4} c="var(--texte)">
          Alertes du stock
        </Title>
        <IconAlertTriangle size={20} color="var(--texte-doux)" />
      </Group>
      {chargement ? (
        <Skeleton h={60} />
      ) : !siteChoisi ? (
        <Text size="sm" c="dimmed">
          Choisissez un site en haut de l'écran pour voir ses alertes (ruptures, péremptions, articles dormants).
        </Text>
      ) : alertes.length === 0 ? (
        <Group gap="xs">
          <IconCircleCheck size={20} color="var(--mantine-color-teal-6)" />
          <Text size="sm" c="dimmed">
            Aucune alerte sur ce site.
          </Text>
        </Group>
      ) : (
        <Stack gap="sm">
          {alertes.map((a) => (
            <UnstyledButton
              key={a.code}
              onClick={() => naviguer(a.lien)}
              p="sm"
              style={{ borderRadius: 12, background: 'var(--fond)', borderLeft: `4px solid var(--mantine-color-${COULEUR_ALERTE[a.niveau]}-6)` }}
            >
              <Text fw={700} size="sm" c="var(--texte)">
                {a.titre}
              </Text>
              <Text size="xs" c="dimmed" lineClamp={2}>
                {a.detail}
              </Text>
            </UnstyledButton>
          ))}
        </Stack>
      )}
    </Card>
  );
}

const COULEUR_NOTIF: Record<Notification['niveau'], string> = { INFO: 'blue', ALERTE: 'orange', URGENT: 'red' };

function DernieresNotifications() {
  const liste = useNotifications(1, false, 5);
  const lue = useMarquerLue();
  const naviguer = useNavigate();
  const elements = liste.data?.elements ?? [];

  return (
    <Card h="100%">
      <Group justify="space-between" mb="md">
        <Title order={4} c="var(--texte)">
          Dernières notifications
        </Title>
        <Anchor component={Link} to="/notifications" size="sm" fw={600}>
          Tout voir
        </Anchor>
      </Group>
      {liste.isLoading ? (
        <Skeleton h={60} />
      ) : elements.length === 0 ? (
        <Group gap="xs">
          <IconBellRinging size={20} color="var(--texte-doux)" />
          <Text size="sm" c="dimmed">
            Pas encore de notification.
          </Text>
        </Group>
      ) : (
        <Stack gap={0}>
          {elements.map((n) => {
            const lien = lienEntite(n.entite, n.entite_id);
            return (
              <UnstyledButton
                key={n.id}
                py="xs"
                style={{ borderBottom: '1px solid var(--bordure)' }}
                onClick={() => {
                  if (!n.lue) lue.mutate(n.id);
                  if (lien) naviguer(lien);
                }}
              >
                <Group gap="sm" wrap="nowrap" align="flex-start">
                  <Badge color={COULEUR_NOTIF[n.niveau]} variant={n.lue ? 'outline' : 'filled'} size="xs" mt={4} circle>
                    {' '}
                  </Badge>
                  <Box miw={0} flex={1}>
                    <Text size="sm" fw={n.lue ? 500 : 700} c="var(--texte)" lineClamp={1}>
                      {n.titre}
                    </Text>
                    <Text size="xs" c="var(--texte-doux)">
                      {depuis(n.cree_le)}
                      {n.site ? ` · ${n.site}` : ''}
                    </Text>
                  </Box>
                </Group>
              </UnstyledButton>
            );
          })}
        </Stack>
      )}
      {liste.isError && (
        <Button variant="subtle" size="xs" mt="sm" leftSection={<IconInfoCircle size={14} />} onClick={() => void liste.refetch()}>
          Réessayer
        </Button>
      )}
    </Card>
  );
}
