import { Anchor, Badge, Box, Group, Select, Table, Text } from '@mantine/core';
import { useState } from 'react';
import { Link, useSearchParams } from 'react-router';
import { useSite } from '@/auth/SiteProvider';
import { Chargement, EnTetePage, ErreurChargement, EtatVide } from '@/components/communs';
import { Bloc } from '@/components/elements';
import { date } from '@/dates';
import { qte } from '@/format';
import { useLots } from '../requetes';

/** Lots en stock, du plus proche de la péremption au plus lointain. */
export function Lots() {
  const { siteId } = useSite();
  const [params] = useSearchParams();
  const [jours, setJours] = useState<string | null>(params.get('peremption') ? '30' : null);
  const lots = useLots({ site_id: siteId, perimes_dans_jours: jours ? Number(jours) : null });

  return (
    <Box>
      <EnTetePage titre="Lots et péremptions" fil={[{ libelle: 'Stock', lien: '/stock' }]} />
      <Bloc
        actions={
          <Select
            w={240}
            placeholder="Tous les lots en stock"
            clearable
            data={[
              { value: '0', label: 'Déjà périmés' },
              { value: '30', label: 'Périment sous 30 jours' },
              { value: '90', label: 'Périment sous 90 jours' },
            ]}
            value={jours}
            onChange={setJours}
          />
        }
      >
        {lots.isError ? (
          <ErreurChargement erreur={lots.error} />
        ) : lots.isLoading ? (
          <Chargement />
        ) : !lots.data?.length ? (
          <EtatVide titre="Aucun lot" />
        ) : (
          <Table.ScrollContainer minWidth={640}>
            <Table verticalSpacing="sm">
              <Table.Thead>
                <Table.Tr>
                  <Table.Th>Article</Table.Th>
                  <Table.Th>Lot</Table.Th>
                  <Table.Th>Site</Table.Th>
                  <Table.Th>Péremption</Table.Th>
                  <Table.Th ta="right">Quantité</Table.Th>
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {lots.data.map((l) => (
                  <Table.Tr key={`${l.lot_id}-${l.site_id}`}>
                    <Table.Td>
                      <Anchor component={Link} to={`/articles/${l.article_id}`} fw={700} size="sm">
                        {l.reference}
                      </Anchor>
                      <Text size="xs" c="dimmed" lineClamp={1}>
                        {l.designation}
                      </Text>
                    </Table.Td>
                    <Table.Td fw={600}>{l.numero}</Table.Td>
                    <Table.Td>{l.site}</Table.Td>
                    <Table.Td>
                      <Group gap={6}>
                        {date(l.date_peremption)}
                        {l.jours_restants !== null && l.jours_restants < 0 && (
                          <Badge color="red" size="sm" tt="none">
                            Périmé
                          </Badge>
                        )}
                        {l.jours_restants !== null && l.jours_restants >= 0 && l.jours_restants <= 30 && (
                          <Badge color="orange" size="sm" tt="none">
                            {l.jours_restants} j
                          </Badge>
                        )}
                      </Group>
                    </Table.Td>
                    <Table.Td ta="right" fw={700}>
                      {qte(l.quantite)}
                    </Table.Td>
                  </Table.Tr>
                ))}
              </Table.Tbody>
            </Table>
          </Table.ScrollContainer>
        )}
      </Bloc>
    </Box>
  );
}
