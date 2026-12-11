import { Badge, Box, Group, Pagination, Select, SimpleGrid, Switch, Table, Text, TextInput } from '@mantine/core';
import { useDebouncedValue } from '@mantine/hooks';
import { IconAlertTriangle, IconBox, IconCoin, IconSearch } from '@tabler/icons-react';
import { useState } from 'react';
import { useNavigate } from 'react-router';
import { useMoi } from '@/auth/AuthProvider';
import { peut } from '@/auth/droits';
import { useSite } from '@/auth/SiteProvider';
import { CarteChiffre, Chargement, EnTetePage, ErreurChargement, EtatVide } from '@/components/communs';
import { Bloc, BoutonDocument } from '@/components/elements';
import { fcfa, fcfaCourt, qte } from '@/format';
import { useEtatStock, useFamilles, useSeuils, useValorisation } from '../requetes';

/** État du stock : une ligne par article (et par site si « tous mes sites »), avec ce qui est réellement disponible. */
export function EtatStock() {
  const moi = useMoi();
  const { siteId } = useSite();
  const naviguer = useNavigate();
  const [recherche, setRecherche] = useState('');
  const [terme] = useDebouncedValue(recherche.trim(), 300);
  const [familleId, setFamilleId] = useState<string | null>(null);
  const [avecZero, setAvecZero] = useState(false);
  const [page, setPage] = useState(1);

  const etat = useEtatStock({ site_id: siteId, recherche: terme, famille_id: familleId, avec_zero: avecZero || undefined, page, taille: 50 });
  const valeur = useValorisation(siteId);
  const seuils = useSeuils(siteId, true);
  const familles = useFamilles();
  const optionsFamilles = (familles.data ?? []).flatMap((f) => [
    { value: f.id, label: f.nom },
    ...f.sous_familles.map((s) => ({ value: s.id, label: `   ${f.nom} › ${s.nom}` })),
  ]);
  const pages = etat.data ? Math.max(1, Math.ceil(etat.data.total / etat.data.taille)) : 1;
  const plusieursSites = siteId === null;

  return (
    <Box>
      <EnTetePage
        titre="État du stock"
        fil={[{ libelle: 'Stock' }]}
        actions={
          siteId && peut(moi, 'stock.consulter', siteId) ? (
            <BoutonDocument chemin="/v1/documents/etiquettes/emplacements" params={{ site_id: siteId }} variant="subtle">
              Étiquettes des emplacements
            </BoutonDocument>
          ) : undefined
        }
      />

      <SimpleGrid cols={{ base: 1, sm: 3 }} mb="lg">
        <CarteChiffre icone={<IconCoin size={28} />} libelle="Valeur du stock (CUMP)" valeur={valeur.data ? fcfaCourt(valeur.data.total) : '…'} degrade />
        <CarteChiffre
          icone={<IconBox size={28} />}
          libelle="Articles en stock"
          valeur={valeur.data ? valeur.data.sites.reduce((s, x) => s + x.nb_articles, 0).toLocaleString('fr-FR') : '…'}
        />
        <CarteChiffre
          icone={<IconAlertTriangle size={28} />}
          libelle="À réapprovisionner"
          valeur={siteId ? (seuils.data?.length ?? '…') : '—'}
          pied={!siteId ? <Text size="xs" c="dimmed">Choisissez un site</Text> : undefined}
          onClick={siteId ? () => naviguer('/stock/seuils?a_commander=1') : undefined}
        />
      </SimpleGrid>

      <Bloc>
        <Group mb="md" gap="sm" align="flex-end" wrap="wrap">
          <TextInput
            flex={1}
            miw={220}
            placeholder="Référence, désignation, marque…"
            leftSection={<IconSearch size={16} />}
            value={recherche}
            onChange={(e) => {
              setRecherche(e.currentTarget.value);
              setPage(1);
            }}
          />
          <Select
            w={240}
            placeholder="Toutes les familles"
            data={optionsFamilles}
            value={familleId}
            onChange={(v) => {
              setFamilleId(v);
              setPage(1);
            }}
            clearable
            searchable
          />
          <Switch label="Afficher les articles à zéro" checked={avecZero} onChange={(e) => setAvecZero(e.currentTarget.checked)} />
        </Group>

        {etat.isError ? (
          <ErreurChargement erreur={etat.error} reessayer={() => void etat.refetch()} />
        ) : etat.isLoading ? (
          <Chargement />
        ) : !etat.data || etat.data.elements.length === 0 ? (
          <EtatVide titre="Aucun article" texte={terme ? `Rien ne correspond à « ${terme} ».` : 'Aucun stock sur ce périmètre.'} />
        ) : (
          <Table.ScrollContainer minWidth={760}>
            <Table highlightOnHover verticalSpacing="sm" style={{ opacity: etat.isPlaceholderData ? 0.6 : 1 }}>
              <Table.Thead>
                <Table.Tr>
                  <Table.Th>Article</Table.Th>
                  {plusieursSites && <Table.Th>Site</Table.Th>}
                  <Table.Th ta="right">En stock</Table.Th>
                  <Table.Th ta="right">Bloqué / réservé</Table.Th>
                  <Table.Th ta="right">Disponible</Table.Th>
                  <Table.Th ta="right">Valeur</Table.Th>
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {etat.data.elements.map((l) => (
                  <Table.Tr key={`${l.site_id}-${l.article_id}`} style={{ cursor: 'pointer' }} onClick={() => naviguer(`/articles/${l.article_id}`)}>
                    <Table.Td>
                      <Text fw={700} size="sm" c="var(--texte)">
                        {l.reference}
                      </Text>
                      <Text size="xs" c="dimmed" lineClamp={1}>
                        {l.designation}
                      </Text>
                    </Table.Td>
                    {plusieursSites && (
                      <Table.Td>
                        <Badge variant="light" color="gray">
                          {l.site}
                        </Badge>
                      </Table.Td>
                    )}
                    <Table.Td ta="right">{qte(l.quantite, l.unite)}</Table.Td>
                    <Table.Td ta="right">
                      <Text size="sm" c="dimmed">
                        {l.quarantaine > 0 || l.reserve > 0 ? `${qte(l.quarantaine)} / ${qte(l.reserve)}` : '—'}
                      </Text>
                    </Table.Td>
                    <Table.Td ta="right">
                      <Text fw={700} size="sm" c={l.disponible <= 0 ? 'red' : 'var(--texte)'}>
                        {qte(l.disponible, l.unite)}
                      </Text>
                    </Table.Td>
                    <Table.Td ta="right">
                      <Text size="sm">{fcfa(l.valeur)}</Text>
                    </Table.Td>
                  </Table.Tr>
                ))}
              </Table.Tbody>
            </Table>
          </Table.ScrollContainer>
        )}
        {pages > 1 && (
          <Group justify="space-between" mt="md">
            <Text size="sm" c="dimmed">
              {etat.data?.total.toLocaleString('fr-FR')} ligne(s)
            </Text>
            <Pagination total={pages} value={page} onChange={setPage} radius="xl" size="sm" />
          </Group>
        )}
      </Bloc>
    </Box>
  );
}
