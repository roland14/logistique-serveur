import { Alert, Anchor, Box, Button, Grid, Group, Modal, NumberInput, Select, SimpleGrid, Stack, Table, Text, Textarea, TextInput } from '@mantine/core';
import { notifications } from '@mantine/notifications';
import { IconAlertCircle, IconArrowBackUp, IconArrowRight, IconPackageImport } from '@tabler/icons-react';
import { useState } from 'react';
import { Link, useParams } from 'react-router';
import { api, ErreurApi, messageErreur } from '@/api/client';
import { useMoi } from '@/auth/AuthProvider';
import { peut } from '@/auth/droits';
import { Chargement, EnTetePage, ErreurChargement } from '@/components/communs';
import { BadgeStatut, Bloc, BoutonDocument, Historique, Info } from '@/components/elements';
import { date } from '@/dates';
import { aujourdhui, qte } from '@/format';
import { useEmplacements, useRafraichirStock, useTransfert } from '../requetes';
import type { Transfert } from '../types';

/** Détail d'un transfert ; réception (avec écarts) sur le site d'arrivée ; annulation tant qu'il est en route. */
export function DetailTransfert() {
  const { id } = useParams();
  const moi = useMoi();
  const transfert = useTransfert(id);
  const [reception, setReception] = useState(false);
  const [annulation, setAnnulation] = useState(false);

  if (transfert.isError) return <ErreurChargement erreur={transfert.error} />;
  if (!transfert.data) return <Chargement />;
  const t = transfert.data;
  const enRoute = t.statut === 'EN_TRANSIT';

  return (
    <Box>
      <EnTetePage
        titre={t.numero}
        fil={[
          { libelle: 'Stock', lien: '/stock' },
          { libelle: 'Transferts', lien: '/stock/transferts' },
        ]}
        actions={
          <Group gap="xs">
            {t.bon_expedition_id && <BoutonDocument chemin={`/v1/documents/bons/${t.bon_expedition_id}`}>Bon d'expédition</BoutonDocument>}
            {t.bon_reception_id && (
              <BoutonDocument chemin={`/v1/documents/bons/${t.bon_reception_id}`} variant="subtle">
                Bon de réception
              </BoutonDocument>
            )}
            {enRoute && peut(moi, 'stock.transfert.recevoir', t.site_arrivee_id) && (
              <Button leftSection={<IconPackageImport size={18} />} onClick={() => setReception(true)}>
                Réceptionner
              </Button>
            )}
            {enRoute && peut(moi, 'stock.annuler', t.site_depart_id) && (
              <Button variant="subtle" color="red" leftSection={<IconArrowBackUp size={18} />} onClick={() => setAnnulation(true)}>
                Annuler
              </Button>
            )}
          </Group>
        }
      />

      {reception ? (
        <FormulaireReception transfert={t} fermer={() => setReception(false)} />
      ) : (
        <Grid gap="lg">
          <Grid.Col span={{ base: 12, lg: 8 }}>
            <Stack gap="lg">
              <Bloc
                titre={
                  <Group gap="xs">
                    <Text fw={700} fz="lg" c="var(--texte)">
                      {t.depart}
                    </Text>
                    <IconArrowRight size={18} />
                    <Text fw={700} fz="lg" c="var(--texte)">
                      {t.arrivee}
                    </Text>
                  </Group>
                }
                actions={<BadgeStatut statut={t.statut} libelle={t.libelle_statut} />}
              >
                <SimpleGrid cols={{ base: 2, sm: 3 }}>
                  <Info libelle="Expédié le">{date(t.date_expedition)}</Info>
                  <Info libelle="Reçu le">{t.date_reception ? date(t.date_reception) : null}</Info>
                  <Info libelle="Transporteur">{t.transporteur}</Info>
                  <Info libelle="Véhicule">{t.vehicule}</Info>
                  <Info libelle="Chauffeur">{t.chauffeur}</Info>
                  <Info libelle="Bons">
                    {t.bon_expedition_id ? (
                      <Anchor component={Link} to={`/stock/bons/${t.bon_expedition_id}`} size="sm">
                        {t.bon_expedition}
                      </Anchor>
                    ) : null}
                    {t.bon_reception_id && (
                      <>
                        {' · '}
                        <Anchor component={Link} to={`/stock/bons/${t.bon_reception_id}`} size="sm">
                          {t.bon_reception}
                        </Anchor>
                      </>
                    )}
                  </Info>
                </SimpleGrid>
                {(t.commentaire || t.commentaire_reception || t.motif_annulation) && (
                  <Stack gap={4} mt="md">
                    {t.commentaire && <Text size="sm" c="dimmed">Expédition : {t.commentaire}</Text>}
                    {t.commentaire_reception && <Text size="sm" c="dimmed">Réception : {t.commentaire_reception}</Text>}
                    {t.motif_annulation && <Text size="sm" c="red">Annulé : {t.motif_annulation}</Text>}
                  </Stack>
                )}
              </Bloc>
              <Bloc titre={`Lignes (${t.lignes.length})`}>
                <Table.ScrollContainer minWidth={620}>
                  <Table verticalSpacing="sm">
                    <Table.Thead>
                      <Table.Tr>
                        <Table.Th>Article</Table.Th>
                        <Table.Th ta="right">Expédié</Table.Th>
                        <Table.Th ta="right">Reçu</Table.Th>
                        <Table.Th>Écart</Table.Th>
                      </Table.Tr>
                    </Table.Thead>
                    <Table.Tbody>
                      {t.lignes.map((l) => (
                        <Table.Tr key={l.id}>
                          <Table.Td>
                            <Anchor component={Link} to={`/articles/${l.article_id}`} fw={700} size="sm">
                              {l.reference}
                            </Anchor>
                            <Text size="xs" c="dimmed" lineClamp={1}>
                              {l.designation}
                            </Text>
                          </Table.Td>
                          <Table.Td ta="right">{qte(l.quantite_expediee, l.unite)}</Table.Td>
                          <Table.Td ta="right">{l.quantite_recue === null ? '—' : qte(l.quantite_recue, l.unite)}</Table.Td>
                          <Table.Td>
                            {l.ecart ? (
                              <Text size="sm" c="orange">
                                −{qte(l.ecart)} {l.motif_ecart ? `(${l.motif_ecart})` : ''}
                              </Text>
                            ) : (
                              '—'
                            )}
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
            <Bloc titre="Historique">
              <Historique lignes={t.historique} />
            </Bloc>
          </Grid.Col>
        </Grid>
      )}

      <ModalAnnulation ouvert={annulation} fermer={() => setAnnulation(false)} transfert={t} />
    </Box>
  );
}

interface SaisieReception {
  quantite: number | '';
  motif: string;
  emplacementId: string | null;
}

/** Réception : par défaut tout est arrivé ; on corrige les lignes où il manque quelque chose (avec un motif). */
function FormulaireReception({ transfert: t, fermer }: { transfert: Transfert; fermer: () => void }) {
  const rafraichir = useRafraichirStock();
  const emplacements = useEmplacements(t.site_arrivee_id);
  const [dateReception, setDateReception] = useState(aujourdhui());
  const [commentaire, setCommentaire] = useState('');
  const [saisies, setSaisies] = useState<Record<string, SaisieReception>>(() =>
    Object.fromEntries(t.lignes.map((l) => [l.id, { quantite: l.quantite_expediee, motif: '', emplacementId: null }])),
  );
  const [envoi, setEnvoi] = useState(false);
  const [erreur, setErreur] = useState<unknown>(null);

  const maj = (id: string, d: Partial<SaisieReception>) => setSaisies((s) => ({ ...s, [id]: { ...s[id], ...d } }));

  const envoyer = async () => {
    setErreur(null);
    setEnvoi(true);
    try {
      await api.post(`/v1/stock/transferts/${t.id}/reception`, {
        date_reception: dateReception,
        commentaire: commentaire.trim() || undefined,
        lignes: t.lignes.map((l) => ({
          ligne_id: l.id,
          quantite_recue: Number(saisies[l.id].quantite) || 0,
          motif_ecart: saisies[l.id].motif.trim() || undefined,
          emplacement_id: saisies[l.id].emplacementId || undefined,
        })),
      });
      rafraichir();
      notifications.show({ color: 'green', message: `Transfert ${t.numero} réceptionné.` });
      fermer();
    } catch (e) {
      setErreur(e);
    } finally {
      setEnvoi(false);
    }
  };

  return (
    <Bloc titre={`Réception à ${t.arrivee}`}>
      <Group mb="md" align="flex-end">
        <TextInput type="date" label="Date de réception" value={dateReception} max={aujourdhui()} min={t.date_expedition} onChange={(e) => setDateReception(e.currentTarget.value)} />
      </Group>
      <Stack gap="sm">
        {t.lignes.map((l) => {
          const s = saisies[l.id];
          const manque = s.quantite !== '' && Number(s.quantite) < l.quantite_expediee;
          return (
            <Box key={l.id} p="sm" style={{ background: 'var(--fond)', borderRadius: 14 }}>
              <Text fw={700} size="sm">
                {l.reference} <Text span c="dimmed" fw={400}>{l.designation}</Text>
              </Text>
              <Text size="xs" c="dimmed" mb="xs">
                Expédié : {qte(l.quantite_expediee, l.unite)}
              </Text>
              <Grid gap="sm">
                <Grid.Col span={{ base: 6, sm: 3 }}>
                  <NumberInput
                    label="Reçu"
                    min={0}
                    max={l.quantite_expediee}
                    decimalSeparator=","
                    value={s.quantite}
                    onChange={(v) => maj(l.id, { quantite: v === '' ? '' : Number(v) })}
                  />
                </Grid.Col>
                {(emplacements.data?.length ?? 0) > 0 && (
                  <Grid.Col span={{ base: 6, sm: 3 }}>
                    <Select
                      label="Ranger dans"
                      placeholder="Emplacement général"
                      clearable
                      data={(emplacements.data ?? []).map((e) => ({ value: e.id, label: e.code }))}
                      value={s.emplacementId}
                      onChange={(v) => maj(l.id, { emplacementId: v })}
                    />
                  </Grid.Col>
                )}
                {manque && (
                  <Grid.Col span={{ base: 12, sm: 6 }}>
                    <TextInput
                      label="Motif de l'écart"
                      required
                      placeholder="Cassé, manquant au déchargement…"
                      value={s.motif}
                      onChange={(e) => maj(l.id, { motif: e.currentTarget.value })}
                    />
                  </Grid.Col>
                )}
              </Grid>
            </Box>
          );
        })}
      </Stack>
      <Textarea label="Commentaire" mt="md" autosize minRows={2} value={commentaire} onChange={(e) => setCommentaire(e.currentTarget.value)} />
      <Text size="xs" c="dimmed" mt="xs">
        Pour les articles à numéros de série, indiquez les appareils manquants depuis le PC (prochain lot) ; ici la quantité suffit si tout est arrivé.
      </Text>
      {erreur !== null && (
        <Alert color="red" icon={<IconAlertCircle />} radius="lg" mt="md">
          {messageErreur(erreur)}
          {erreur instanceof ErreurApi && Object.values(erreur.champs).length > 0 && ` ${Object.values(erreur.champs).join(' ')}`}
        </Alert>
      )}
      <Group justify="flex-end" mt="lg">
        <Button variant="subtle" color="gray" onClick={fermer}>
          Retour
        </Button>
        <Button loading={envoi} onClick={() => void envoyer()} leftSection={<IconPackageImport size={18} />}>
          Valider la réception
        </Button>
      </Group>
    </Bloc>
  );
}

function ModalAnnulation({ ouvert, fermer, transfert: t }: { ouvert: boolean; fermer: () => void; transfert: Transfert }) {
  const rafraichir = useRafraichirStock();
  const [motif, setMotif] = useState('');
  const [envoi, setEnvoi] = useState(false);
  const [erreur, setErreur] = useState<unknown>(null);
  return (
    <Modal opened={ouvert} onClose={fermer} title={`Annuler le transfert ${t.numero}`} centered radius="xl">
      <Stack>
        <Text size="sm">Le stock revient au site de départ ({t.depart}). C'est définitif.</Text>
        <Textarea label="Motif" required minRows={2} value={motif} onChange={(e) => setMotif(e.currentTarget.value)} />
        {erreur !== null && <Alert color="red">{messageErreur(erreur)}</Alert>}
        <Group justify="flex-end">
          <Button variant="subtle" color="gray" onClick={fermer}>
            Retour
          </Button>
          <Button
            color="red"
            disabled={motif.trim().length < 5}
            loading={envoi}
            onClick={async () => {
              setEnvoi(true);
              setErreur(null);
              try {
                await api.post(`/v1/stock/transferts/${t.id}/annuler`, { motif: motif.trim() });
                rafraichir();
                fermer();
              } catch (e) {
                setErreur(e);
              } finally {
                setEnvoi(false);
              }
            }}
          >
            Annuler le transfert
          </Button>
        </Group>
      </Stack>
    </Modal>
  );
}
