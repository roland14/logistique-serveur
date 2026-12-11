import { Alert, Anchor, Badge, Box, Button, Grid, Group, Modal, NumberInput, SimpleGrid, Stack, Table, Text, Textarea } from '@mantine/core';
import { notifications } from '@mantine/notifications';
import { IconCheck, IconCircleX, IconInfoCircle, IconLock, IconPackageExport, IconX } from '@tabler/icons-react';
import { useState } from 'react';
import { Link, useParams } from 'react-router';
import { api, messageErreur } from '@/api/client';
import { useMoi } from '@/auth/AuthProvider';
import { peut } from '@/auth/droits';
import { Chargement, EnTetePage, ErreurChargement } from '@/components/communs';
import { Bloc, BoutonDocument, Historique, Info } from '@/components/elements';
import { date, dateHeure } from '@/dates';
import { qte } from '@/format';
import { useDemande, useRafraichirDemandes } from '../requetes';
import type { Demande } from '../types';
import { BadgesDemande } from './ListeDemandes';
import { ServiceDemande } from './ServiceDemande';

type Action = 'approuver' | 'rejeter' | 'cloturer' | 'annuler' | null;

/** Une demande : où elle en est, et les actions possibles selon le rôle (approuver, servir, clôturer, annuler). */
export function DetailDemande() {
  const { id } = useParams();
  const moi = useMoi();
  const demande = useDemande(id);
  const [action, setAction] = useState<Action>(null);
  const [service, setService] = useState(false);

  if (demande.isError) return <ErreurChargement erreur={demande.error} />;
  if (!demande.data) return <Chargement />;
  const d = demande.data;
  const auteur = d.saisie_par_id === moi.utilisateur.id;
  const resteTotal = d.lignes.reduce((s, l) => s + (l.reste_a_servir ?? 0), 0);
  const dejaServi = d.lignes.some((l) => l.quantite_servie > 0);

  const peutApprouver = d.statut === 'SOUMISE' && peut(moi, 'demandes.approuver', d.site_id) && !auteur;
  const peutServir = d.statut === 'APPROUVEE' && resteTotal > 0 && peut(moi, 'stock.sortie.saisir', d.site_id);
  const peutCloturer = d.statut === 'APPROUVEE' && dejaServi && resteTotal > 0 && peut(moi, 'demandes.gerer', d.site_id);
  const peutAnnuler =
    !dejaServi && ((auteur && d.statut === 'SOUMISE') || (['SOUMISE', 'APPROUVEE'].includes(d.statut) && peut(moi, 'demandes.gerer', d.site_id)));

  if (service) return <ServiceDemande demande={d} fermer={() => setService(false)} />;

  return (
    <Box>
      <EnTetePage
        titre={d.numero}
        fil={[{ libelle: 'Demandes', lien: '/demandes' }]}
        actions={
          <Group gap="xs">
            {peut(moi, 'demandes.consulter', d.site_id) && <BoutonDocument chemin={`/v1/documents/demandes/${d.id}`}>Imprimer</BoutonDocument>}
            {peutServir && (
              <Button leftSection={<IconPackageExport size={18} />} onClick={() => setService(true)}>
                Servir
              </Button>
            )}
            {peutApprouver && (
              <>
                <Button color="teal" leftSection={<IconCheck size={18} />} onClick={() => setAction('approuver')}>
                  Approuver
                </Button>
                <Button variant="light" color="red" leftSection={<IconX size={18} />} onClick={() => setAction('rejeter')}>
                  Rejeter
                </Button>
              </>
            )}
            {peutCloturer && (
              <Button variant="subtle" leftSection={<IconLock size={18} />} onClick={() => setAction('cloturer')}>
                Clôturer le reste
              </Button>
            )}
            {peutAnnuler && (
              <Button variant="subtle" color="red" leftSection={<IconCircleX size={18} />} onClick={() => setAction('annuler')}>
                Annuler
              </Button>
            )}
          </Group>
        }
      />

      {d.statut === 'SOUMISE' && auteur && peut(moi, 'demandes.approuver', d.site_id) && (
        <Alert color="blue" icon={<IconInfoCircle />} radius="lg" mb="lg">
          Vous avez saisi cette demande : une autre personne doit l'approuver.
        </Alert>
      )}
      {(d.statut === 'REJETEE' || d.statut === 'ANNULEE' || d.statut === 'CLOTUREE') && (d.commentaire_traitement || d.motif_cloture) && (
        <Alert color={d.statut === 'REJETEE' ? 'red' : 'gray'} icon={<IconInfoCircle />} radius="lg" mb="lg" title={d.libelle_statut}>
          {d.motif_cloture ?? d.commentaire_traitement}
          {d.cloturee_par ? ` — ${d.cloturee_par}` : d.traitee_par ? ` — ${d.traitee_par}` : ''}
        </Alert>
      )}

      <Grid gap="lg">
        <Grid.Col span={{ base: 12, lg: 8 }}>
          <Stack gap="lg">
            <Bloc titre={d.objet} actions={<BadgesDemande d={d} />}>
              <SimpleGrid cols={{ base: 2, sm: 3 }}>
                <Info libelle="Magasin">{d.site}</Info>
                <Info libelle="Direction">{d.direction}</Info>
                <Info libelle="Demandeur">
                  {d.demandeur}
                  {d.service ? ` · ${d.service}` : ''}
                </Info>
                <Info libelle="Demandée le">{date(d.date_demande)}</Info>
                <Info libelle="Souhaitée pour le">{d.date_souhaitee ? date(d.date_souhaitee) : null}</Info>
                <Info libelle="Saisie par">{d.saisie_par}</Info>
                {d.traitee_par && (
                  <Info libelle={d.statut === 'REJETEE' ? 'Rejetée par' : 'Approuvée par'}>
                    {d.traitee_par}
                    {d.traitee_le ? `, ${dateHeure(d.traitee_le)}` : ''}
                  </Info>
                )}
              </SimpleGrid>
              {d.commentaire && (
                <Text size="sm" c="dimmed" mt="md">
                  {d.commentaire}
                </Text>
              )}
              {d.statut === 'APPROUVEE' && d.commentaire_traitement && (
                <Text size="sm" mt="xs">
                  Approbation : {d.commentaire_traitement}
                </Text>
              )}
            </Bloc>

            <Bloc titre={`Articles (${d.lignes.length})`}>
              <Table.ScrollContainer minWidth={600}>
                <Table verticalSpacing="sm">
                  <Table.Thead>
                    <Table.Tr>
                      <Table.Th>Article</Table.Th>
                      <Table.Th ta="right">Demandé</Table.Th>
                      <Table.Th ta="right">Approuvé</Table.Th>
                      <Table.Th ta="right">Servi</Table.Th>
                      <Table.Th ta="right">Reste</Table.Th>
                      <Table.Th ta="right">Au magasin</Table.Th>
                    </Table.Tr>
                  </Table.Thead>
                  <Table.Tbody>
                    {d.lignes.map((l) => (
                      <Table.Tr key={l.id}>
                        <Table.Td>
                          <Anchor component={Link} to={`/articles/${l.article_id}`} fw={700} size="sm">
                            {l.reference}
                          </Anchor>
                          <Text size="xs" c="dimmed" lineClamp={1}>
                            {l.designation}
                          </Text>
                          {l.commentaire && (
                            <Text size="xs" fs="italic">
                              {l.commentaire}
                            </Text>
                          )}
                        </Table.Td>
                        <Table.Td ta="right">{qte(l.quantite_demandee, l.unite)}</Table.Td>
                        <Table.Td ta="right">
                          {l.quantite_approuvee === null ? (
                            '—'
                          ) : (
                            <Text size="sm" c={l.quantite_approuvee < l.quantite_demandee ? 'orange' : undefined} fw={600}>
                              {qte(l.quantite_approuvee)}
                            </Text>
                          )}
                        </Table.Td>
                        <Table.Td ta="right">{l.quantite_servie ? qte(l.quantite_servie) : '—'}</Table.Td>
                        <Table.Td ta="right" fw={700}>
                          {l.reste_a_servir ? qte(l.reste_a_servir) : '—'}
                        </Table.Td>
                        <Table.Td ta="right">
                          <Text size="sm" c={l.disponible_magasin < (l.reste_a_servir ?? l.quantite_demandee) ? 'red' : 'dimmed'}>
                            {qte(l.disponible_magasin)}
                          </Text>
                        </Table.Td>
                      </Table.Tr>
                    ))}
                  </Table.Tbody>
                </Table>
              </Table.ScrollContainer>
            </Bloc>
          </Stack>
        </Grid.Col>

        <Grid.Col span={{ base: 12, lg: 4 }}>
          <Stack gap="lg">
            {d.bons_de_sortie.length > 0 && (
              <Bloc titre="Bons de sortie">
                <Stack gap={6}>
                  {d.bons_de_sortie.map((b) => (
                    <Group key={b.piece_id} justify="space-between">
                      <Anchor component={Link} to={`/stock/bons/${b.piece_id}`} fw={600} size="sm">
                        {b.numero}
                      </Anchor>
                      <Group gap={6}>
                        <Text size="xs" c="dimmed">
                          {date(b.date)}
                        </Text>
                        {b.statut === 'ANNULE' && (
                          <Badge size="xs" color="gray" tt="none">
                            Annulé
                          </Badge>
                        )}
                      </Group>
                    </Group>
                  ))}
                </Stack>
              </Bloc>
            )}
            <Bloc titre="Historique">
              <Historique lignes={d.historique} />
            </Bloc>
          </Stack>
        </Grid.Col>
      </Grid>

      {action === 'approuver' && <ModalApprobation demande={d} fermer={() => setAction(null)} />}
      {(action === 'rejeter' || action === 'cloturer' || action === 'annuler') && (
        <ModalMotif demande={d} action={action} fermer={() => setAction(null)} />
      )}
    </Box>
  );
}

/** Approbation : tout par défaut ; on peut réduire une quantité (0 = refusée pour cette ligne). */
function ModalApprobation({ demande: d, fermer }: { demande: Demande; fermer: () => void }) {
  const rafraichir = useRafraichirDemandes();
  const [quantites, setQuantites] = useState<Record<string, number | ''>>(() => Object.fromEntries(d.lignes.map((l) => [l.id, l.quantite_demandee])));
  const [commentaire, setCommentaire] = useState('');
  const [envoi, setEnvoi] = useState(false);
  const [erreur, setErreur] = useState<unknown>(null);

  const valider = async () => {
    setEnvoi(true);
    setErreur(null);
    try {
      await api.post(`/v1/demandes/${d.id}/approuver`, {
        commentaire: commentaire.trim() || undefined,
        lignes: d.lignes.map((l) => ({ ligne_id: l.id, quantite_approuvee: Number(quantites[l.id]) || 0 })),
      });
      rafraichir();
      notifications.show({ color: 'green', message: `Demande ${d.numero} approuvée.` });
      fermer();
    } catch (e) {
      setErreur(e);
    } finally {
      setEnvoi(false);
    }
  };

  return (
    <Modal opened onClose={fermer} title={`Approuver ${d.numero}`} centered radius="xl" size="lg">
      <Stack>
        <Text size="sm" c="dimmed">
          Ajustez les quantités si besoin. Le stock approuvé est réservé pour cette demande jusqu'au service.
        </Text>
        {d.lignes.map((l) => (
          <Group key={l.id} justify="space-between" wrap="nowrap" gap="sm">
            <Box miw={0}>
              <Text size="sm" fw={700}>
                {l.reference}
              </Text>
              <Text size="xs" c="dimmed" lineClamp={1}>
                Demandé {qte(l.quantite_demandee, l.unite)} · au magasin {qte(l.disponible_magasin)}
              </Text>
            </Box>
            <NumberInput
              w={130}
              min={0}
              max={l.quantite_demandee}
              decimalSeparator=","
              value={quantites[l.id]}
              onChange={(v) => setQuantites((q) => ({ ...q, [l.id]: v === '' ? '' : Number(v) }))}
            />
          </Group>
        ))}
        <Textarea label="Commentaire (facultatif)" autosize minRows={2} value={commentaire} onChange={(e) => setCommentaire(e.currentTarget.value)} />
        {erreur !== null && <Alert color="red">{messageErreur(erreur)}</Alert>}
        <Group justify="flex-end">
          <Button variant="subtle" color="gray" onClick={fermer}>
            Retour
          </Button>
          <Button color="teal" loading={envoi} onClick={() => void valider()}>
            Approuver
          </Button>
        </Group>
      </Stack>
    </Modal>
  );
}

const TEXTES = {
  rejeter: { titre: 'Rejeter', explication: 'La demande est refusée. Le demandeur verra le motif.', bouton: 'Rejeter la demande', couleur: 'red' },
  cloturer: {
    titre: 'Clôturer le reste de',
    explication: "Ce qui n'a pas été servi ne le sera pas (rupture, besoin annulé…). Les réservations restantes sont libérées.",
    bouton: 'Clôturer',
    couleur: 'marque',
  },
  annuler: { titre: 'Annuler', explication: 'La demande est abandonnée. Les réservations sont libérées.', bouton: 'Annuler la demande', couleur: 'red' },
} as const;

function ModalMotif({ demande: d, action, fermer }: { demande: Demande; action: 'rejeter' | 'cloturer' | 'annuler'; fermer: () => void }) {
  const rafraichir = useRafraichirDemandes();
  const t = TEXTES[action];
  const [motif, setMotif] = useState('');
  const [envoi, setEnvoi] = useState(false);
  const [erreur, setErreur] = useState<unknown>(null);
  return (
    <Modal opened onClose={fermer} title={`${t.titre} ${d.numero}`} centered radius="xl">
      <Stack>
        <Text size="sm">{t.explication}</Text>
        <Textarea
          label="Motif"
          required
          minRows={2}
          value={motif}
          onChange={(e) => setMotif(e.currentTarget.value)}
          error={motif && motif.trim().length < 5 ? 'Au moins 5 caractères.' : undefined}
        />
        {erreur !== null && <Alert color="red">{messageErreur(erreur)}</Alert>}
        <Group justify="flex-end">
          <Button variant="subtle" color="gray" onClick={fermer}>
            Retour
          </Button>
          <Button
            color={t.couleur}
            disabled={motif.trim().length < 5}
            loading={envoi}
            onClick={async () => {
              setEnvoi(true);
              setErreur(null);
              try {
                await api.post(`/v1/demandes/${d.id}/${action}`, { motif: motif.trim() });
                rafraichir();
                fermer();
              } catch (e) {
                setErreur(e);
              } finally {
                setEnvoi(false);
              }
            }}
          >
            {t.bouton}
          </Button>
        </Group>
      </Stack>
    </Modal>
  );
}
