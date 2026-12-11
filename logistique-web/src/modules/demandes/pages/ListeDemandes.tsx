import { Badge, Box, Button, Group, Pagination, Select, Table, Tabs, Text, TextInput } from '@mantine/core';
import { useDebouncedValue } from '@mantine/hooks';
import { IconFlame, IconPlus, IconSearch } from '@tabler/icons-react';
import { useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router';
import { useMoi } from '@/auth/AuthProvider';
import { peut } from '@/auth/droits';
import { useSite } from '@/auth/SiteProvider';
import { Chargement, EnTetePage, ErreurChargement, EtatVide } from '@/components/communs';
import { Bloc } from '@/components/elements';
import { date } from '@/dates';
import { useDirections } from '../../stock/requetes';
import { useDemandes } from '../requetes';
import type { DemandeResume } from '../types';

type Onglet = 'a_approuver' | 'a_servir' | 'miennes' | 'toutes';

export const COULEUR_STATUT: Record<string, string> = {
  SOUMISE: 'orange',
  APPROUVEE: 'blue',
  REJETEE: 'red',
  CLOTUREE: 'gray',
  ANNULEE: 'gray',
};

export function BadgesDemande({ d }: { d: Pick<DemandeResume, 'statut' | 'libelle_statut' | 'avancement' | 'libelle_avancement' | 'priorite'> }) {
  return (
    <Group gap={4} wrap="nowrap">
      {d.priorite === 'URGENTE' && (
        <Badge color="red" variant="filled" leftSection={<IconFlame size={12} />} tt="none">
          Urgente
        </Badge>
      )}
      <Badge color={COULEUR_STATUT[d.statut]} variant="light" tt="none">
        {d.statut === 'APPROUVEE' && d.avancement ? d.libelle_avancement : d.libelle_statut}
      </Badge>
    </Group>
  );
}

/**
 * Demandes de matériel. Des onglets selon le rôle :
 * à approuver (chef), à servir (magasin), mes demandes (qui saisit), toutes (qui consulte).
 */
export function ListeDemandes() {
  const moi = useMoi();
  const { siteId } = useSite();
  const naviguer = useNavigate();
  const [params] = useSearchParams();

  const onglets: Array<{ valeur: Onglet; libelle: string }> = [
    ...(peut(moi, 'demandes.approuver') ? [{ valeur: 'a_approuver' as const, libelle: 'À approuver' }] : []),
    ...(peut(moi, 'stock.sortie.saisir') && peut(moi, 'demandes.consulter') ? [{ valeur: 'a_servir' as const, libelle: 'À servir' }] : []),
    ...(peut(moi, 'demandes.saisir') ? [{ valeur: 'miennes' as const, libelle: 'Mes demandes' }] : []),
    ...(peut(moi, 'demandes.consulter') ? [{ valeur: 'toutes' as const, libelle: 'Toutes' }] : []),
  ];
  // Onglet choisi par le lien de l'accueil (?statut=SOUMISE, ?statut=APPROUVEE, ?miennes=1)
  const demande: Onglet | null =
    params.get('miennes') === '1' ? 'miennes' : params.get('statut') === 'SOUMISE' ? 'a_approuver' : params.get('statut') === 'APPROUVEE' ? 'a_servir' : null;
  const [onglet, setOnglet] = useState<Onglet>(
    demande && onglets.some((o) => o.valeur === demande) ? demande : (onglets[0]?.valeur ?? 'miennes'),
  );
  const [statut, setStatut] = useState<string | null>(null);
  const [directionId, setDirectionId] = useState<string | null>(null);
  const [recherche, setRecherche] = useState('');
  const [terme] = useDebouncedValue(recherche.trim(), 300);
  const [page, setPage] = useState(1);
  const directions = useDirections();

  const filtres = {
    site_id: onglet === 'miennes' ? null : siteId,
    statut: onglet === 'a_approuver' ? 'SOUMISE' : onglet === 'toutes' || onglet === 'miennes' ? statut : null,
    a_servir: onglet === 'a_servir' || undefined,
    miennes: onglet === 'miennes' || undefined,
    direction_id: directionId,
    recherche: terme,
    page,
    taille: 50,
  };
  const liste = useDemandes(filtres);
  const pages = liste.data ? Math.max(1, Math.ceil(liste.data.total / liste.data.taille)) : 1;

  return (
    <Box>
      <EnTetePage
        titre="Demandes de matériel"
        fil={[{ libelle: 'Demandes' }]}
        actions={
          peut(moi, 'demandes.saisir') && (
            <Button leftSection={<IconPlus size={18} />} onClick={() => naviguer('/demandes/nouvelle')}>
              Nouvelle demande
            </Button>
          )
        }
      />
      <Bloc>
        <Tabs
          value={onglet}
          onChange={(v) => {
            setOnglet((v as Onglet) ?? 'miennes');
            setStatut(null);
            setPage(1);
          }}
          mb="md"
        >
          <Tabs.List>
            {onglets.map((o) => (
              <Tabs.Tab key={o.valeur} value={o.valeur}>
                {o.libelle}
              </Tabs.Tab>
            ))}
          </Tabs.List>
        </Tabs>

        <Group mb="md" gap="sm" wrap="wrap">
          <TextInput
            flex={1}
            miw={200}
            placeholder="N°, demandeur, objet, service…"
            leftSection={<IconSearch size={16} />}
            value={recherche}
            onChange={(e) => {
              setRecherche(e.currentTarget.value);
              setPage(1);
            }}
          />
          <Select
            w={220}
            placeholder="Toutes les directions"
            clearable
            searchable
            data={(directions.data ?? []).map((d) => ({ value: d.id, label: d.nom }))}
            value={directionId}
            onChange={(v) => {
              setDirectionId(v);
              setPage(1);
            }}
          />
          {(onglet === 'toutes' || onglet === 'miennes') && (
            <Select
              w={200}
              placeholder="Tous les statuts"
              clearable
              data={[
                { value: 'SOUMISE', label: "En attente d'approbation" },
                { value: 'APPROUVEE', label: 'Approuvées' },
                { value: 'REJETEE', label: 'Rejetées' },
                { value: 'CLOTUREE', label: 'Clôturées' },
                { value: 'ANNULEE', label: 'Annulées' },
              ]}
              value={statut}
              onChange={(v) => {
                setStatut(v);
                setPage(1);
              }}
            />
          )}
        </Group>

        {liste.isError ? (
          <ErreurChargement erreur={liste.error} reessayer={() => void liste.refetch()} />
        ) : liste.isLoading ? (
          <Chargement />
        ) : !liste.data || liste.data.elements.length === 0 ? (
          <EtatVide
            titre={onglet === 'a_approuver' ? 'Rien à approuver' : onglet === 'a_servir' ? 'Rien à servir' : 'Aucune demande'}
            texte={onglet === 'miennes' ? 'Vos demandes apparaîtront ici, avec leur avancement.' : undefined}
          />
        ) : (
          <Table.ScrollContainer minWidth={780}>
            <Table highlightOnHover verticalSpacing="sm" style={{ opacity: liste.isPlaceholderData ? 0.6 : 1 }}>
              <Table.Thead>
                <Table.Tr>
                  <Table.Th>N°</Table.Th>
                  <Table.Th>Objet</Table.Th>
                  <Table.Th>Direction / demandeur</Table.Th>
                  <Table.Th>Date</Table.Th>
                  <Table.Th ta="center">Lignes</Table.Th>
                  <Table.Th>Statut</Table.Th>
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {liste.data.elements.map((d) => (
                  <Table.Tr key={d.id} style={{ cursor: 'pointer' }} onClick={() => naviguer(`/demandes/${d.id}`)}>
                    <Table.Td>
                      <Text fw={700} size="sm" c="var(--texte)">
                        {d.numero}
                      </Text>
                      {siteId === null && (
                        <Badge size="xs" variant="light" color="gray">
                          {d.site}
                        </Badge>
                      )}
                    </Table.Td>
                    <Table.Td>
                      <Text size="sm" lineClamp={1}>
                        {d.objet}
                      </Text>
                    </Table.Td>
                    <Table.Td>
                      <Text size="sm" fw={600}>
                        {d.direction_code}
                      </Text>
                      <Text size="xs" c="dimmed" lineClamp={1}>
                        {d.demandeur}
                        {d.service ? ` · ${d.service}` : ''}
                      </Text>
                    </Table.Td>
                    <Table.Td>
                      <Text size="sm">{date(d.date_demande)}</Text>
                      {d.date_souhaitee && (
                        <Text size="xs" c="dimmed">
                          souhaitée {date(d.date_souhaitee)}
                        </Text>
                      )}
                    </Table.Td>
                    <Table.Td ta="center">{d.nb_lignes}</Table.Td>
                    <Table.Td>
                      <BadgesDemande d={d} />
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
