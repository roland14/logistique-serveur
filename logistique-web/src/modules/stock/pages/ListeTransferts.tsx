import { Box, Button, Group, Pagination, SegmentedControl, Select, Table, Text } from '@mantine/core';
import { IconArrowRight, IconPlus } from '@tabler/icons-react';
import { useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router';
import { useMoi } from '@/auth/AuthProvider';
import { peut } from '@/auth/droits';
import { useSite } from '@/auth/SiteProvider';
import { Chargement, EnTetePage, ErreurChargement, EtatVide } from '@/components/communs';
import { BadgeStatut, Bloc } from '@/components/elements';
import { date } from '@/dates';
import { useTransferts } from '../requetes';

export function ListeTransferts() {
  const moi = useMoi();
  const { siteId } = useSite();
  const naviguer = useNavigate();
  const [params] = useSearchParams();
  const [statut, setStatut] = useState<string | null>(params.get('statut'));
  const [sens, setSens] = useState<string>('tous');
  const [page, setPage] = useState(1);
  const liste = useTransferts({ site_id: siteId, statut, sens: sens === 'tous' ? null : sens, page, taille: 50 });
  const pages = liste.data ? Math.max(1, Math.ceil(liste.data.total / liste.data.taille)) : 1;

  return (
    <Box>
      <EnTetePage
        titre="Transferts"
        fil={[{ libelle: 'Stock', lien: '/stock' }]}
        actions={
          peut(moi, 'stock.transfert.expedier') && (
            <Button leftSection={<IconPlus size={18} />} onClick={() => naviguer('/stock/transferts/nouveau')}>
              Expédier un transfert
            </Button>
          )
        }
      />
      <Bloc>
        <Group mb="md" gap="sm" wrap="wrap">
          <SegmentedControl
            radius="xl"
            value={sens}
            onChange={(v) => {
              setSens(v);
              setPage(1);
            }}
            data={[
              { value: 'tous', label: 'Tous' },
              { value: 'entrant', label: 'À recevoir chez nous' },
              { value: 'sortant', label: 'Envoyés' },
            ]}
          />
          <Select
            w={200}
            placeholder="Tous les statuts"
            clearable
            data={[
              { value: 'EN_TRANSIT', label: 'En route' },
              { value: 'RECU', label: 'Reçus' },
              { value: 'RECU_AVEC_ECART', label: 'Reçus avec écart' },
              { value: 'ANNULE', label: 'Annulés' },
            ]}
            value={statut}
            onChange={(v) => {
              setStatut(v);
              setPage(1);
            }}
          />
        </Group>
        {liste.isError ? (
          <ErreurChargement erreur={liste.error} />
        ) : liste.isLoading ? (
          <Chargement />
        ) : !liste.data || liste.data.elements.length === 0 ? (
          <EtatVide titre="Aucun transfert" />
        ) : (
          <Table.ScrollContainer minWidth={720}>
            <Table highlightOnHover verticalSpacing="sm">
              <Table.Thead>
                <Table.Tr>
                  <Table.Th>N°</Table.Th>
                  <Table.Th>Trajet</Table.Th>
                  <Table.Th>Expédié le</Table.Th>
                  <Table.Th>Transport</Table.Th>
                  <Table.Th ta="center">Lignes</Table.Th>
                  <Table.Th>Statut</Table.Th>
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {liste.data.elements.map((t) => (
                  <Table.Tr key={t.id} style={{ cursor: 'pointer' }} onClick={() => naviguer(`/stock/transferts/${t.id}`)}>
                    <Table.Td fw={700}>{t.numero}</Table.Td>
                    <Table.Td>
                      <Group gap={4} wrap="nowrap">
                        <Text size="sm" fw={600}>
                          {t.depart}
                        </Text>
                        <IconArrowRight size={14} />
                        <Text size="sm" fw={600}>
                          {t.arrivee}
                        </Text>
                      </Group>
                    </Table.Td>
                    <Table.Td>{date(t.date_expedition)}</Table.Td>
                    <Table.Td>
                      <Text size="sm" c="dimmed" lineClamp={1}>
                        {[t.transporteur, t.vehicule, t.chauffeur].filter(Boolean).join(' · ') || '—'}
                      </Text>
                    </Table.Td>
                    <Table.Td ta="center">{t.nb_lignes}</Table.Td>
                    <Table.Td>
                      <BadgeStatut statut={t.statut} libelle={t.libelle_statut} />
                    </Table.Td>
                  </Table.Tr>
                ))}
              </Table.Tbody>
            </Table>
          </Table.ScrollContainer>
        )}
        {pages > 1 && (
          <Group justify="flex-end" mt="md">
            <Pagination total={pages} value={page} onChange={setPage} radius="xl" size="sm" />
          </Group>
        )}
      </Bloc>
    </Box>
  );
}
