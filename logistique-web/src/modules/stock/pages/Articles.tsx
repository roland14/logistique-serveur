import { Badge, Box, Group, Pagination, Select, Table, Text, TextInput } from '@mantine/core';
import { useDebouncedValue } from '@mantine/hooks';
import { IconSearch } from '@tabler/icons-react';
import { useState } from 'react';
import { useNavigate } from 'react-router';
import { Chargement, EnTetePage, ErreurChargement, EtatVide } from '@/components/communs';
import { Bloc } from '@/components/elements';
import { useArticles, useFamilles } from '../requetes';

export const TYPES_ARTICLE: Record<string, string> = {
  CONSOMMABLE: 'Consommable',
  EQUIPEMENT: 'Équipement',
  OUTILLAGE: 'Outillage',
  PIECE_VEHICULE: 'Pièce véhicule',
};

export const SUIVIS: Record<string, string> = { AUCUN: '', SERIE: 'N° de série', LOT: 'Par lot' };

/** Catalogue des articles (consultation ; la création et la modification viendront avec l'administration). */
export function Articles() {
  const naviguer = useNavigate();
  const [recherche, setRecherche] = useState('');
  const [terme] = useDebouncedValue(recherche.trim(), 300);
  const [familleId, setFamilleId] = useState<string | null>(null);
  const [type, setType] = useState<string | null>(null);
  const [page, setPage] = useState(1);
  const familles = useFamilles();
  const liste = useArticles({ recherche: terme, famille_id: familleId, type_article: type, page, taille: 50 });
  const pages = liste.data ? Math.max(1, Math.ceil(liste.data.total / liste.data.taille)) : 1;

  return (
    <Box>
      <EnTetePage titre="Articles" fil={[{ libelle: 'Stock', lien: '/stock' }]} />
      <Bloc>
        <Group mb="md" gap="sm" wrap="wrap">
          <TextInput
            flex={1}
            miw={220}
            placeholder="Référence, désignation, marque, ancien code…"
            leftSection={<IconSearch size={16} />}
            value={recherche}
            onChange={(e) => {
              setRecherche(e.currentTarget.value);
              setPage(1);
            }}
          />
          <Select
            w={220}
            placeholder="Toutes les familles"
            clearable
            searchable
            data={(familles.data ?? []).flatMap((f) => [{ value: f.id, label: f.nom }, ...f.sous_familles.map((s) => ({ value: s.id, label: `${f.nom} › ${s.nom}` }))])}
            value={familleId}
            onChange={(v) => {
              setFamilleId(v);
              setPage(1);
            }}
          />
          <Select
            w={180}
            placeholder="Tous les types"
            clearable
            data={Object.entries(TYPES_ARTICLE).map(([value, label]) => ({ value, label }))}
            value={type}
            onChange={(v) => {
              setType(v);
              setPage(1);
            }}
          />
        </Group>
        {liste.isError ? (
          <ErreurChargement erreur={liste.error} />
        ) : liste.isLoading ? (
          <Chargement />
        ) : !liste.data || liste.data.elements.length === 0 ? (
          <EtatVide titre="Aucun article" />
        ) : (
          <Table.ScrollContainer minWidth={640}>
            <Table highlightOnHover verticalSpacing="sm">
              <Table.Thead>
                <Table.Tr>
                  <Table.Th>Référence</Table.Th>
                  <Table.Th>Désignation</Table.Th>
                  <Table.Th>Famille</Table.Th>
                  <Table.Th>Type</Table.Th>
                  <Table.Th>Unité</Table.Th>
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {liste.data.elements.map((a) => (
                  <Table.Tr key={a.id} style={{ cursor: 'pointer' }} onClick={() => naviguer(`/articles/${a.id}`)}>
                    <Table.Td>
                      <Text fw={700} size="sm" c="var(--texte)">
                        {a.reference}
                      </Text>
                    </Table.Td>
                    <Table.Td>
                      <Text size="sm">{a.designation}</Text>
                      {a.mode_suivi !== 'AUCUN' && (
                        <Badge size="xs" variant="light" color="grape" tt="none">
                          {SUIVIS[a.mode_suivi]}
                        </Badge>
                      )}
                    </Table.Td>
                    <Table.Td>
                      <Text size="sm" c="dimmed">
                        {a.famille?.nom ?? '—'}
                      </Text>
                    </Table.Td>
                    <Table.Td>
                      <Text size="sm">{TYPES_ARTICLE[a.type_article] ?? a.type_article}</Text>
                    </Table.Td>
                    <Table.Td>{a.unite.code}</Table.Td>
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
