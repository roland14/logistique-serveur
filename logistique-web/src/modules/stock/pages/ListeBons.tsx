import { Badge, Box, Button, Group, Pagination, Select, Table, Text, TextInput } from '@mantine/core';
import { useDebouncedValue } from '@mantine/hooks';
import { IconPlus, IconSearch } from '@tabler/icons-react';
import { useState } from 'react';
import { useNavigate } from 'react-router';
import { useMoi } from '@/auth/AuthProvider';
import { peut } from '@/auth/droits';
import { useSite } from '@/auth/SiteProvider';
import { Chargement, EnTetePage, ErreurChargement, EtatVide } from '@/components/communs';
import { BadgeStatut, Bloc } from '@/components/elements';
import { date } from '@/dates';
import { useBons } from '../requetes';

export const TYPES_PIECE: Record<string, string> = {
  BE: "Bon d'entrée",
  BS: 'Bon de sortie',
  AN: 'Annulation',
  AJ: 'Ajustement',
  DP: 'Déplacement',
  BT: 'Expédition de transfert',
  BR: 'Réception de transfert',
};

interface Props {
  /** Liste limitée à un type (écrans Entrées et Sorties) */
  typePiece?: 'BE' | 'BS';
}

/** Liste des bons, avec filtres. Les écrans « Entrées » et « Sorties » sont la même liste, filtrée. */
export function ListeBons({ typePiece }: Props) {
  const moi = useMoi();
  const { siteId } = useSite();
  const naviguer = useNavigate();
  const [type, setType] = useState<string | null>(typePiece ?? null);
  const [statut, setStatut] = useState<string | null>(null);
  const [du, setDu] = useState('');
  const [au, setAu] = useState('');
  const [recherche, setRecherche] = useState('');
  const [terme] = useDebouncedValue(recherche.trim(), 300);
  const [page, setPage] = useState(1);
  const typeEffectif = typePiece ?? type;
  const voitListe = peut(moi, 'stock.consulter');

  const bons = useBons({ site_id: siteId, type_piece: typeEffectif, statut, du: du || null, au: au || null, recherche: terme, page, taille: 50 });
  const pages = bons.data ? Math.max(1, Math.ceil(bons.data.total / bons.data.taille)) : 1;

  const titre = typePiece === 'BE' ? 'Entrées' : typePiece === 'BS' ? 'Sorties' : 'Bons';
  const nouveau =
    typePiece === 'BE' && peut(moi, 'stock.entree.saisir')
      ? { libelle: 'Nouvelle entrée', lien: '/stock/entrees/nouvelle' }
      : typePiece === 'BS' && peut(moi, 'stock.sortie.saisir')
        ? { libelle: 'Nouvelle sortie', lien: '/stock/sorties/nouvelle' }
        : null;

  return (
    <Box>
      <EnTetePage
        titre={titre}
        fil={[{ libelle: 'Stock', lien: '/stock' }]}
        actions={
          nouveau && (
            <Button leftSection={<IconPlus size={18} />} onClick={() => naviguer(nouveau.lien)}>
              {nouveau.libelle}
            </Button>
          )
        }
      />
      {!voitListe ? (
        <EtatVide titre="Saisie seulement" texte="Vous pouvez saisir des bons, mais pas consulter la liste (droit « consulter le stock »)." />
      ) : (
        <Bloc>
          <Group mb="md" gap="sm" wrap="wrap" align="flex-end">
            <TextInput
              flex={1}
              miw={200}
              placeholder="N° de bon, fournisseur, BL, demandeur, projet…"
              leftSection={<IconSearch size={16} />}
              value={recherche}
              onChange={(e) => {
                setRecherche(e.currentTarget.value);
                setPage(1);
              }}
            />
            {!typePiece && (
              <Select
                w={210}
                placeholder="Tous les types"
                clearable
                data={Object.entries(TYPES_PIECE).map(([value, label]) => ({ value, label }))}
                value={type}
                onChange={(v) => {
                  setType(v);
                  setPage(1);
                }}
              />
            )}
            <Select
              w={150}
              placeholder="Tous statuts"
              clearable
              data={[
                { value: 'VALIDE', label: 'Valides' },
                { value: 'ANNULE', label: 'Annulés' },
              ]}
              value={statut}
              onChange={setStatut}
            />
            <TextInput type="date" w={160} value={du} onChange={(e) => setDu(e.currentTarget.value)} aria-label="Du" />
            <TextInput type="date" w={160} value={au} onChange={(e) => setAu(e.currentTarget.value)} aria-label="Au" />
          </Group>

          {bons.isError ? (
            <ErreurChargement erreur={bons.error} />
          ) : bons.isLoading ? (
            <Chargement />
          ) : !bons.data || bons.data.elements.length === 0 ? (
            <EtatVide titre="Aucun bon" />
          ) : (
            <Table.ScrollContainer minWidth={760}>
              <Table highlightOnHover verticalSpacing="sm" style={{ opacity: bons.isPlaceholderData ? 0.6 : 1 }}>
                <Table.Thead>
                  <Table.Tr>
                    <Table.Th>N°</Table.Th>
                    <Table.Th>Date</Table.Th>
                    <Table.Th>Nature</Table.Th>
                    <Table.Th>Tiers</Table.Th>
                    <Table.Th ta="center">Lignes</Table.Th>
                    <Table.Th>Statut</Table.Th>
                  </Table.Tr>
                </Table.Thead>
                <Table.Tbody>
                  {bons.data.elements.map((b) => (
                    <Table.Tr key={b.id} style={{ cursor: 'pointer' }} onClick={() => naviguer(`/stock/bons/${b.id}`)}>
                      <Table.Td>
                        <Text fw={700} size="sm" c="var(--texte)">
                          {b.numero}
                        </Text>
                        {siteId === null && (
                          <Badge size="xs" variant="light" color="gray">
                            {b.site}
                          </Badge>
                        )}
                      </Table.Td>
                      <Table.Td>{date(b.date_piece)}</Table.Td>
                      <Table.Td>
                        <Text size="sm">{b.libelle_nature}</Text>
                      </Table.Td>
                      <Table.Td>
                        <Text size="sm" c="dimmed" lineClamp={1}>
                          {b.fournisseur ?? b.beneficiaire ?? b.demandeur ?? b.direction ?? '—'}
                          {b.numero_bl ? ` · BL ${b.numero_bl}` : ''}
                        </Text>
                      </Table.Td>
                      <Table.Td ta="center">{b.nb_lignes}</Table.Td>
                      <Table.Td>
                        <BadgeStatut statut={b.statut} libelle={b.statut === 'VALIDE' ? 'Valide' : 'Annulé'} />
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
      )}
    </Box>
  );
}
