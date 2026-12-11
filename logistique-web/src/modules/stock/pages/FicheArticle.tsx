import { Anchor, Badge, Box, Grid, Group, Select, SimpleGrid, Stack, Table, Tabs, Text, TextInput } from '@mantine/core';
import { IconBuildingWarehouse, IconHistory, IconMapPin, IconPackages } from '@tabler/icons-react';
import { useState } from 'react';
import { Link, useParams } from 'react-router';
import { useMoi } from '@/auth/AuthProvider';
import { peut } from '@/auth/droits';
import { useSite } from '@/auth/SiteProvider';
import { Chargement, EnTetePage, ErreurChargement, EtatVide } from '@/components/communs';
import { Bloc, BoutonDocument, Info } from '@/components/elements';
import { date } from '@/dates';
import { fcfa, qte } from '@/format';
import { useArticle, useDisponible, useFicheStock, useStockParEmplacement } from '../requetes';
import { SUIVIS, TYPES_ARTICLE } from './Articles';

/** Fiche article : identité, disponible par site, emplacements, mouvements (fiche de stock), conditionnements, étiquettes. */
export function FicheArticle() {
  const { id } = useParams();
  const moi = useMoi();
  const { siteId, sites } = useSite();
  const article = useArticle(id);
  const voitStock = peut(moi, 'stock.consulter');
  const disponible = useDisponible(voitStock ? id : null);
  // Site de la fiche : celui de l'en-tête, sinon le premier où l'article est présent
  const [siteFiche, setSiteFiche] = useState<string | null>(null);
  const site = siteFiche ?? siteId ?? disponible.data?.sites[0]?.site_id ?? sites[0]?.id ?? null;

  if (article.isError) return <ErreurChargement erreur={article.error} />;
  if (!article.data) return <Chargement />;
  const a = article.data;

  return (
    <Box>
      <EnTetePage
        titre={a.reference}
        fil={[
          { libelle: 'Stock', lien: '/stock' },
          { libelle: 'Articles', lien: '/articles' },
        ]}
        actions={
          voitStock && (
            <Group gap="xs">
              <BoutonDocument chemin="/v1/documents/etiquettes/articles" params={{ article_ids: [a.id] }}>
                Étiquette article
              </BoutonDocument>
              {a.conditionnements.length > 0 && (
                <BoutonDocument
                  chemin="/v1/documents/etiquettes/conditionnements"
                  params={{ conditionnement_ids: a.conditionnements.filter((k) => k.actif).map((k) => k.id) }}
                  variant="subtle"
                >
                  Étiquettes cartons
                </BoutonDocument>
              )}
            </Group>
          )
        }
      />

      <Grid gap="lg">
        <Grid.Col span={{ base: 12, md: 4 }}>
          <Bloc titre={a.designation}>
            <Stack gap="sm">
              <Group gap="xs">
                <Badge variant="light" tt="none">
                  {TYPES_ARTICLE[a.type_article] ?? a.type_article}
                </Badge>
                {a.mode_suivi !== 'AUCUN' && (
                  <Badge variant="light" color="grape" tt="none">
                    {SUIVIS[a.mode_suivi]}
                  </Badge>
                )}
                {a.perissable && (
                  <Badge variant="light" color="orange" tt="none">
                    Périssable
                  </Badge>
                )}
                {!a.actif && (
                  <Badge color="gray" tt="none">
                    Inactif
                  </Badge>
                )}
              </Group>
              <SimpleGrid cols={2}>
                <Info libelle="Unité">{a.unite.code}</Info>
                <Info libelle="Famille">{a.famille?.nom}</Info>
                <Info libelle="Marque">{a.marque}</Info>
                <Info libelle="Modèle">{a.modele}</Info>
                <Info libelle="Réf. fabricant">{a.reference_fabricant}</Info>
                <Info libelle="Code-barres">{a.code_barres}</Info>
              </SimpleGrid>
              {a.description && <Info libelle="Description">{a.description}</Info>}
              {a.codes.length > 0 && (
                <Info libelle="Autres codes">
                  <Group gap={4}>
                    {a.codes.map((c) => (
                      <Badge key={c.id} variant="outline" color="gray" tt="none">
                        {c.code}
                      </Badge>
                    ))}
                  </Group>
                </Info>
              )}
              {a.conditionnements.length > 0 && (
                <Info libelle="Conditionnements">
                  <Stack gap={2}>
                    {a.conditionnements.map((k) => (
                      <Text key={k.id} size="sm" c={k.actif ? undefined : 'dimmed'} td={k.actif ? undefined : 'line-through'}>
                        {k.texte}
                        {k.code_barres ? ` · ${k.code_barres}` : ''}
                      </Text>
                    ))}
                  </Stack>
                </Info>
              )}
            </Stack>
          </Bloc>
        </Grid.Col>

        <Grid.Col span={{ base: 12, md: 8 }}>
          {!voitStock ? (
            <EtatVide titre="Stock non visible" texte="Vous n'avez pas le droit de consulter le stock." />
          ) : (
            <Stack gap="lg">
              <Bloc titre="Disponible par site">
                {disponible.isLoading ? (
                  <Chargement />
                ) : !disponible.data || disponible.data.sites.length === 0 ? (
                  <Text size="sm" c="dimmed">
                    Aucun stock sur vos sites.
                  </Text>
                ) : (
                  <Table.ScrollContainer minWidth={520}>
                    <Table verticalSpacing="xs">
                      <Table.Thead>
                        <Table.Tr>
                          <Table.Th>Site</Table.Th>
                          <Table.Th ta="right">En stock</Table.Th>
                          <Table.Th ta="right">Quarantaine</Table.Th>
                          <Table.Th ta="right">Réservé</Table.Th>
                          <Table.Th ta="right">Disponible</Table.Th>
                          <Table.Th ta="right">En route</Table.Th>
                        </Table.Tr>
                      </Table.Thead>
                      <Table.Tbody>
                        {disponible.data.sites.map((s) => (
                          <Table.Tr key={s.site_id} bg={s.site_id === site ? 'var(--fond)' : undefined}>
                            <Table.Td fw={700}>{s.site}</Table.Td>
                            <Table.Td ta="right">{qte(s.quantite)}</Table.Td>
                            <Table.Td ta="right">{s.quarantaine ? qte(s.quarantaine) : '—'}</Table.Td>
                            <Table.Td ta="right">{s.reserve ? qte(s.reserve) : '—'}</Table.Td>
                            <Table.Td ta="right">
                              <Text fw={700} size="sm">
                                {qte(s.disponible, disponible.data.unite)}
                              </Text>
                              {s.disponible_en_conditionnements && (
                                <Text size="xs" c="dimmed">
                                  {s.disponible_en_conditionnements}
                                </Text>
                              )}
                            </Table.Td>
                            <Table.Td ta="right">{s.en_transit ? qte(s.en_transit) : '—'}</Table.Td>
                          </Table.Tr>
                        ))}
                      </Table.Tbody>
                    </Table>
                  </Table.ScrollContainer>
                )}
              </Bloc>

              <Bloc
                titre="Sur un site"
                actions={
                  <Select
                    w={200}
                    leftSection={<IconBuildingWarehouse size={16} />}
                    data={sites.map((s) => ({ value: s.id, label: s.code }))}
                    value={site}
                    onChange={setSiteFiche}
                    allowDeselect={false}
                  />
                }
              >
                <Tabs defaultValue="emplacements" keepMounted={false}>
                  <Tabs.List mb="md">
                    <Tabs.Tab value="emplacements" leftSection={<IconMapPin size={16} />}>
                      Emplacements
                    </Tabs.Tab>
                    <Tabs.Tab value="mouvements" leftSection={<IconHistory size={16} />}>
                      Mouvements
                    </Tabs.Tab>
                  </Tabs.List>
                  <Tabs.Panel value="emplacements">
                    <Emplacements articleId={a.id} siteId={site} unite={a.unite.code} />
                  </Tabs.Panel>
                  <Tabs.Panel value="mouvements">
                    <Mouvements articleId={a.id} siteId={site} />
                  </Tabs.Panel>
                </Tabs>
              </Bloc>
            </Stack>
          )}
        </Grid.Col>
      </Grid>
    </Box>
  );
}

function Emplacements({ articleId, siteId, unite }: { articleId: string; siteId: string | null; unite: string }) {
  const liste = useStockParEmplacement(articleId, siteId);
  if (liste.isError) return <ErreurChargement erreur={liste.error} />;
  if (liste.isLoading) return <Chargement />;
  if (!liste.data?.length)
    return (
      <Group gap="xs">
        <IconPackages size={18} color="var(--texte-doux)" />
        <Text size="sm" c="dimmed">
          Pas de stock sur ce site.
        </Text>
      </Group>
    );
  return (
    <Table.ScrollContainer minWidth={480}>
      <Table verticalSpacing="xs">
        <Table.Thead>
          <Table.Tr>
            <Table.Th>Emplacement</Table.Th>
            <Table.Th>Lot</Table.Th>
            <Table.Th>Péremption</Table.Th>
            <Table.Th ta="right">Quantité</Table.Th>
          </Table.Tr>
        </Table.Thead>
        <Table.Tbody>
          {liste.data.map((l, i) => (
            <Table.Tr key={i}>
              <Table.Td>
                <Text fw={700} size="sm">
                  {l.emplacement}
                </Text>
                {l.type_emplacement === 'QUARANTAINE' && (
                  <Badge size="xs" color="orange" tt="none">
                    Quarantaine
                  </Badge>
                )}
                {l.series.length > 0 && (
                  <Text size="xs" c="dimmed" lineClamp={2}>
                    {l.series.join(', ')}
                  </Text>
                )}
              </Table.Td>
              <Table.Td>{l.lot ?? '—'}</Table.Td>
              <Table.Td>{date(l.date_peremption)}</Table.Td>
              <Table.Td ta="right" fw={700}>
                {qte(l.quantite, unite)}
              </Table.Td>
            </Table.Tr>
          ))}
        </Table.Tbody>
      </Table>
    </Table.ScrollContainer>
  );
}

function Mouvements({ articleId, siteId }: { articleId: string; siteId: string | null }) {
  const [du, setDu] = useState('');
  const [au, setAu] = useState('');
  const fiche = useFicheStock(articleId, siteId, du || null, au || null);

  return (
    <Box>
      <Group mb="sm" gap="sm">
        <TextInput type="date" label="Du" value={du} onChange={(e) => setDu(e.currentTarget.value)} w={170} size="sm" />
        <TextInput type="date" label="Au" value={au} onChange={(e) => setAu(e.currentTarget.value)} w={170} size="sm" />
      </Group>
      {fiche.isError ? (
        <ErreurChargement erreur={fiche.error} />
      ) : !fiche.data ? (
        <Chargement />
      ) : fiche.data.lignes.length === 0 ? (
        <Text size="sm" c="dimmed">
          Aucun mouvement sur la période.
        </Text>
      ) : (
        <>
          <Group gap="lg" mb="sm">
            <Text size="sm">
              Solde initial <b>{qte(fiche.data.solde_initial)}</b>
            </Text>
            <Text size="sm" c="teal">
              Entrées <b>{qte(fiche.data.total_entrees)}</b>
            </Text>
            <Text size="sm" c="red">
              Sorties <b>{qte(fiche.data.total_sorties)}</b>
            </Text>
            <Text size="sm">
              Solde final <b>{qte(fiche.data.solde_final, fiche.data.unite)}</b>
            </Text>
          </Group>
          <Table.ScrollContainer minWidth={720}>
            <Table verticalSpacing="xs" striped>
              <Table.Thead>
                <Table.Tr>
                  <Table.Th>Date</Table.Th>
                  <Table.Th>Bon</Table.Th>
                  <Table.Th>Nature</Table.Th>
                  <Table.Th>Tiers</Table.Th>
                  <Table.Th ta="right">Entrée</Table.Th>
                  <Table.Th ta="right">Sortie</Table.Th>
                  <Table.Th ta="right">Solde</Table.Th>
                  <Table.Th ta="right">Coût unit.</Table.Th>
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {[...fiche.data.lignes].reverse().map((m, i) => (
                  <Table.Tr key={i}>
                    <Table.Td>{date(m.date)}</Table.Td>
                    <Table.Td>
                      <Anchor component={Link} to={`/stock/bons/${m.piece_id}`} size="sm" fw={600}>
                        {m.numero}
                      </Anchor>
                    </Table.Td>
                    <Table.Td>
                      <Text size="sm">{m.nature}</Text>
                    </Table.Td>
                    <Table.Td>
                      <Text size="sm" c="dimmed" lineClamp={1}>
                        {m.tiers ?? '—'}
                      </Text>
                    </Table.Td>
                    <Table.Td ta="right" c="teal">
                      {m.entree !== null ? qte(m.entree) : ''}
                    </Table.Td>
                    <Table.Td ta="right" c="red">
                      {m.sortie !== null ? qte(m.sortie) : ''}
                    </Table.Td>
                    <Table.Td ta="right" fw={700}>
                      {qte(m.solde)}
                    </Table.Td>
                    <Table.Td ta="right">{fcfa(m.cout_unitaire)}</Table.Td>
                  </Table.Tr>
                ))}
              </Table.Tbody>
            </Table>
          </Table.ScrollContainer>
        </>
      )}
    </Box>
  );
}
