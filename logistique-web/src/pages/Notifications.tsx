import { Badge, Box, Button, Card, Group, Pagination, SegmentedControl, Stack, Text, UnstyledButton } from '@mantine/core';
import { IconChecks } from '@tabler/icons-react';
import { useState } from 'react';
import { useNavigate } from 'react-router';
import { useMarquerLue, useNotifications, useToutLire } from '@/api/requetes';
import type { Notification } from '@/api/types';
import { Chargement, EnTetePage, ErreurChargement, EtatVide } from '@/components/communs';
import { lienEntite } from '@/config/menu';
import { dateHeure, depuis } from '@/dates';

const NIVEAU: Record<Notification['niveau'], { couleur: string; libelle: string }> = {
  INFO: { couleur: 'blue', libelle: 'Info' },
  ALERTE: { couleur: 'orange', libelle: 'Alerte' },
  URGENT: { couleur: 'red', libelle: 'Urgent' },
};

export function Notifications() {
  const [page, setPage] = useState(1);
  const [filtre, setFiltre] = useState<'toutes' | 'non_lues'>('non_lues');
  const liste = useNotifications(page, filtre === 'non_lues');
  const lue = useMarquerLue();
  const toutLire = useToutLire();
  const naviguer = useNavigate();
  const pages = liste.data ? Math.max(1, Math.ceil(liste.data.total / liste.data.taille)) : 1;

  const ouvrir = (n: Notification) => {
    if (!n.lue) lue.mutate(n.id);
    const lien = lienEntite(n.entite, n.entite_id);
    if (lien) naviguer(lien);
  };

  return (
    <Box>
      <EnTetePage
        titre="Notifications"
        fil={[{ libelle: 'Accueil', lien: '/' }]}
        actions={
          <Button variant="light" leftSection={<IconChecks size={18} />} loading={toutLire.isPending} onClick={() => toutLire.mutate()}>
            Tout marquer comme lu
          </Button>
        }
      />
      <SegmentedControl
        mb="md"
        radius="xl"
        value={filtre}
        onChange={(v) => {
          setFiltre(v as typeof filtre);
          setPage(1);
        }}
        data={[
          { value: 'non_lues', label: 'Non lues' },
          { value: 'toutes', label: 'Toutes' },
        ]}
      />

      {liste.isError ? (
        <ErreurChargement erreur={liste.error} reessayer={() => void liste.refetch()} />
      ) : liste.isLoading ? (
        <Chargement />
      ) : !liste.data || liste.data.elements.length === 0 ? (
        <EtatVide titre={filtre === 'non_lues' ? 'Tout est lu' : 'Aucune notification'} texte="Les alertes et les demandes qui vous concernent apparaîtront ici." />
      ) : (
        <Card p={0}>
          <Stack gap={0}>
            {liste.data.elements.map((n) => (
              <UnstyledButton key={n.id} onClick={() => ouvrir(n)} p="md" style={{ borderBottom: '1px solid var(--bordure)' }}>
                <Group justify="space-between" wrap="nowrap" align="flex-start" gap="md">
                  <Box miw={0}>
                    <Group gap="xs" mb={4}>
                      <Badge color={NIVEAU[n.niveau].couleur} variant={n.lue ? 'light' : 'filled'} size="sm">
                        {NIVEAU[n.niveau].libelle}
                      </Badge>
                      {n.site && (
                        <Badge color="gray" variant="light" size="sm">
                          {n.site}
                        </Badge>
                      )}
                    </Group>
                    <Text fw={n.lue ? 500 : 700} c="var(--texte)">
                      {n.titre}
                    </Text>
                    {n.message && (
                      <Text size="sm" c="dimmed">
                        {n.message}
                      </Text>
                    )}
                  </Box>
                  <Text size="xs" c="var(--texte-doux)" title={dateHeure(n.cree_le)} style={{ whiteSpace: 'nowrap' }}>
                    {depuis(n.cree_le)}
                  </Text>
                </Group>
              </UnstyledButton>
            ))}
          </Stack>
        </Card>
      )}
      {pages > 1 && (
        <Group justify="center" mt="lg">
          <Pagination total={pages} value={page} onChange={setPage} radius="xl" />
        </Group>
      )}
    </Box>
  );
}
