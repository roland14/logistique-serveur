import { Alert, Anchor, Box, Button, Grid, Group, Modal, SimpleGrid, Stack, Table, Text, Textarea } from '@mantine/core';
import { notifications } from '@mantine/notifications';
import { IconArrowBackUp, IconInfoCircle } from '@tabler/icons-react';
import { useState } from 'react';
import { Link, useParams } from 'react-router';
import { messageErreur } from '@/api/client';
import { useMoi } from '@/auth/AuthProvider';
import { peut } from '@/auth/droits';
import { Chargement, EnTetePage, ErreurChargement } from '@/components/communs';
import { BadgeStatut, Bloc, BoutonDocument, Historique, Info } from '@/components/elements';
import { date } from '@/dates';
import { fcfa, qte } from '@/format';
import { useAnnulerBon, useBon } from '../requetes';
import { TYPES_PIECE } from './ListeBons';

/** Détail d'un bon : en-tête, lignes (avec lots et numéros de série), historique ; impression, étiquettes, annulation. */
export function DetailBon() {
  const { id } = useParams();
  const moi = useMoi();
  const bon = useBon(id);
  const [annulation, setAnnulation] = useState(false);

  if (bon.isError) return <ErreurChargement erreur={bon.error} />;
  if (!bon.data) return <Chargement />;
  const b = bon.data;
  const total = b.lignes.reduce((s, l) => s + (l.valeur ?? 0), 0);
  const annulable = b.statut === 'VALIDE' && ['BE', 'BS'].includes(b.type_piece) && peut(moi, 'stock.annuler', b.site_id);

  return (
    <Box>
      <EnTetePage
        titre={b.numero}
        fil={[
          { libelle: 'Stock', lien: '/stock' },
          { libelle: 'Bons', lien: '/stock/bons' },
        ]}
        actions={
          <Group gap="xs">
            <BoutonDocument chemin={`/v1/documents/bons/${b.id}`}>Imprimer le bon</BoutonDocument>
            {b.type_piece === 'BE' && (
              <BoutonDocument chemin={`/v1/documents/etiquettes/bons/${b.id}`} variant="subtle">
                Étiquettes
              </BoutonDocument>
            )}
            {annulable && (
              <Button variant="subtle" color="red" leftSection={<IconArrowBackUp size={18} />} onClick={() => setAnnulation(true)}>
                Annuler
              </Button>
            )}
          </Group>
        }
      />

      {b.statut === 'ANNULE' && (
        <Alert color="gray" icon={<IconInfoCircle />} mb="lg" radius="lg" title="Bon annulé">
          {b.motif_annulation}
          {b.annulee_par && ` — contre-passé par le bon ${b.annulee_par}.`}
        </Alert>
      )}

      <Grid gap="lg">
        <Grid.Col span={{ base: 12, lg: 8 }}>
          <Stack gap="lg">
            <Bloc titre={TYPES_PIECE[b.type_piece] ?? b.type_piece} actions={<BadgeStatut statut={b.statut} libelle={b.statut === 'VALIDE' ? 'Valide' : 'Annulé'} />}>
              <SimpleGrid cols={{ base: 2, sm: 3 }} spacing="md">
                <Info libelle="Nature">{b.libelle_nature}</Info>
                <Info libelle="Date">{date(b.date_piece)}</Info>
                <Info libelle="Site">{b.site}</Info>
                {b.fournisseur && <Info libelle="Fournisseur / provenance">{b.fournisseur}</Info>}
                {b.numero_bl && <Info libelle="N° de BL">{b.numero_bl}</Info>}
                {b.direction && <Info libelle="Direction">{b.direction}</Info>}
                {b.demandeur && <Info libelle="Demandeur">{b.demandeur}</Info>}
                {b.beneficiaire && <Info libelle="Bénéficiaire">{b.beneficiaire}</Info>}
                {b.projet && <Info libelle="Projet / chantier">{b.projet}</Info>}
                {b.reference_externe && <Info libelle="Référence">{b.reference_externe}</Info>}
                {b.piece_origine && <Info libelle="Bon d'origine">{b.piece_origine}</Info>}
                <Info libelle="Saisi par">{b.cree_par}</Info>
              </SimpleGrid>
              {b.commentaire && (
                <Text size="sm" mt="md" c="dimmed">
                  {b.commentaire}
                </Text>
              )}
            </Bloc>

            <Bloc titre={`Lignes (${b.lignes.length})`}>
              <Table.ScrollContainer minWidth={700}>
                <Table verticalSpacing="sm">
                  <Table.Thead>
                    <Table.Tr>
                      <Table.Th>Article</Table.Th>
                      <Table.Th>Emplacement</Table.Th>
                      <Table.Th>Lot / séries</Table.Th>
                      <Table.Th ta="right">Quantité</Table.Th>
                      <Table.Th ta="right">Coût unit.</Table.Th>
                      <Table.Th ta="right">Valeur</Table.Th>
                    </Table.Tr>
                  </Table.Thead>
                  <Table.Tbody>
                    {b.lignes.map((l) => (
                      <Table.Tr key={l.ligne}>
                        <Table.Td>
                          <Anchor component={Link} to={`/articles/${l.article_id}`} fw={700} size="sm">
                            {l.reference}
                          </Anchor>
                          <Text size="xs" c="dimmed" lineClamp={1}>
                            {l.designation}
                          </Text>
                        </Table.Td>
                        <Table.Td>{l.emplacement}</Table.Td>
                        <Table.Td>
                          {l.lot && (
                            <Text size="sm">
                              Lot {l.lot}
                              {l.date_peremption ? ` (${date(l.date_peremption)})` : ''}
                            </Text>
                          )}
                          {l.series.length > 0 && (
                            <Text size="xs" c="dimmed" lineClamp={3} title={l.series.join(', ')}>
                              {l.series.join(', ')}
                            </Text>
                          )}
                          {!l.lot && l.series.length === 0 && '—'}
                        </Table.Td>
                        <Table.Td ta="right" fw={700} c={l.sens > 0 ? 'teal' : 'red'}>
                          {l.sens > 0 ? '+' : '−'}
                          {qte(l.quantite, l.unite)}
                        </Table.Td>
                        <Table.Td ta="right">{fcfa(l.cout_unitaire)}</Table.Td>
                        <Table.Td ta="right">{fcfa(l.valeur)}</Table.Td>
                      </Table.Tr>
                    ))}
                  </Table.Tbody>
                  <Table.Tfoot>
                    <Table.Tr>
                      <Table.Th colSpan={5} ta="right">
                        Total
                      </Table.Th>
                      <Table.Th ta="right">{fcfa(total)}</Table.Th>
                    </Table.Tr>
                  </Table.Tfoot>
                </Table>
              </Table.ScrollContainer>
            </Bloc>
          </Stack>
        </Grid.Col>
        <Grid.Col span={{ base: 12, lg: 4 }}>
          <Bloc titre="Historique">
            <Historique lignes={b.historique} />
          </Bloc>
        </Grid.Col>
      </Grid>

      <ModalAnnulation ouvert={annulation} fermer={() => setAnnulation(false)} bonId={b.id} numero={b.numero} />
    </Box>
  );
}

function ModalAnnulation({ ouvert, fermer, bonId, numero }: { ouvert: boolean; fermer: () => void; bonId: string; numero: string }) {
  const [motif, setMotif] = useState('');
  const annuler = useAnnulerBon(bonId);

  return (
    <Modal opened={ouvert} onClose={fermer} title={`Annuler le bon ${numero}`} centered radius="xl">
      <Stack>
        <Text size="sm">
          Un bon validé ne s'efface pas : l'annulation crée un bon inverse qui remet le stock comme avant. C'est définitif.
        </Text>
        <Textarea
          label="Motif"
          placeholder="ex. Erreur de quantité, matériel non retiré…"
          required
          minRows={2}
          value={motif}
          onChange={(e) => setMotif(e.currentTarget.value)}
          error={motif && motif.trim().length < 5 ? 'Au moins 5 caractères.' : undefined}
        />
        {annuler.isError && (
          <Alert color="red" radius="lg">
            {messageErreur(annuler.error)}
          </Alert>
        )}
        <Group justify="flex-end">
          <Button variant="subtle" color="gray" onClick={fermer}>
            Retour
          </Button>
          <Button
            color="red"
            loading={annuler.isPending}
            disabled={motif.trim().length < 5}
            onClick={() =>
              annuler.mutate(motif.trim(), {
                onSuccess: () => {
                  notifications.show({ color: 'green', message: `Bon ${numero} annulé.` });
                  fermer();
                },
              })
            }
          >
            Annuler le bon
          </Button>
        </Group>
      </Stack>
    </Modal>
  );
}
