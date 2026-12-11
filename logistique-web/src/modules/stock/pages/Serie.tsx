import { Anchor, Box, Group, SimpleGrid, Stack, Table, Text } from '@mantine/core';
import { Link, useParams } from 'react-router';
import { Chargement, EnTetePage, ErreurChargement, EtatVide } from '@/components/communs';
import { BadgeStatut, Bloc, Info } from '@/components/elements';
import { date } from '@/dates';
import { useTraceSerie } from '../requetes';

/** Traçabilité d'un numéro de série : où il est, et tout son parcours (bons, sites, emplacements). */
export function Serie() {
  const { numero } = useParams();
  const trace = useTraceSerie(numero);

  return (
    <Box>
      <EnTetePage titre={`N° de série ${numero ?? ''}`} fil={[{ libelle: 'Stock', lien: '/stock' }]} />
      {trace.isError ? (
        <ErreurChargement erreur={trace.error} />
      ) : trace.isLoading ? (
        <Chargement />
      ) : !trace.data?.length ? (
        <EtatVide titre="Numéro inconnu" texte="Aucun appareil avec ce numéro dans votre périmètre." />
      ) : (
        <Stack gap="lg">
          {trace.data.map((s) => (
            <Bloc
              key={s.id}
              titre={
                <Box>
                  <Anchor component={Link} to={`/articles/${s.article_id}`} fw={700} fz="lg">
                    {s.reference}
                  </Anchor>
                  <Text size="sm" c="dimmed">
                    {s.designation}
                  </Text>
                </Box>
              }
              actions={<BadgeStatut statut={s.statut} libelle={s.libelle_statut} />}
            >
              <SimpleGrid cols={{ base: 2, sm: 3 }} mb="md">
                <Info libelle="Site">{s.site}</Info>
                <Info libelle="Emplacement">{s.emplacement}</Info>
                {s.transfert && <Info libelle="Transfert">{s.transfert}</Info>}
              </SimpleGrid>
              <Table.ScrollContainer minWidth={600}>
                <Table verticalSpacing="xs">
                  <Table.Thead>
                    <Table.Tr>
                      <Table.Th>Date</Table.Th>
                      <Table.Th>Bon</Table.Th>
                      <Table.Th>Mouvement</Table.Th>
                      <Table.Th>Lieu</Table.Th>
                      <Table.Th>Tiers</Table.Th>
                    </Table.Tr>
                  </Table.Thead>
                  <Table.Tbody>
                    {s.historique.map((h, i) => (
                      <Table.Tr key={i}>
                        <Table.Td>{date(h.date)}</Table.Td>
                        <Table.Td>
                          <Anchor component={Link} to={`/stock/bons/${h.piece_id}`} size="sm" fw={600}>
                            {h.bon}
                          </Anchor>
                        </Table.Td>
                        <Table.Td>
                          <Group gap={4}>
                            <Text size="sm" c={h.sens > 0 ? 'teal' : 'red'} fw={700}>
                              {h.sens > 0 ? 'Entrée' : 'Sortie'}
                            </Text>
                            <Text size="sm" c="dimmed">
                              {h.nature}
                            </Text>
                          </Group>
                        </Table.Td>
                        <Table.Td>
                          {h.site} · {h.emplacement}
                        </Table.Td>
                        <Table.Td>{h.tiers ?? '—'}</Table.Td>
                      </Table.Tr>
                    ))}
                  </Table.Tbody>
                </Table>
              </Table.ScrollContainer>
            </Bloc>
          ))}
        </Stack>
      )}
    </Box>
  );
}
