import { Alert, Box, Button, Grid, Group, NumberInput, Paper, Select, Stack, TagsInput, Text, Textarea, TextInput } from '@mantine/core';
import { notifications } from '@mantine/notifications';
import { IconAlertCircle, IconBarcode, IconPackageExport } from '@tabler/icons-react';
import { useRef, useState } from 'react';
import { useNavigate } from 'react-router';
import { api, ErreurApi, messageErreur } from '@/api/client';
import { useMoi } from '@/auth/AuthProvider';
import { peut } from '@/auth/droits';
import { EnTetePage } from '@/components/communs';
import { Bloc } from '@/components/elements';
import { qte } from '@/format';
import { useScanPourCetEcran } from '@/scan/ScanContexte';
import { useEmplacements } from '../../stock/requetes';
import { bip } from '../../stock/saisie/lignes';
import type { LectureCode } from '../../stock/types';
import { useRafraichirDemandes } from '../requetes';
import type { Demande, LigneDemande } from '../types';

interface Saisie {
  quantite: number | '';
  emplacementId: string | null;
  lot: string;
  series: string[];
}

/**
 * Service d'une demande approuvée au magasin : on part du reste à servir, on ajuste (ou on scanne),
 * et le bon de sortie est créé et rattaché à la demande. On peut servir en plusieurs fois.
 */
export function ServiceDemande({ demande: d, fermer }: { demande: Demande; fermer: () => void }) {
  const moi = useMoi();
  const naviguer = useNavigate();
  const rafraichir = useRafraichirDemandes();
  const emplacements = useEmplacements(d.site_id, peut(moi, 'stock.consulter', d.site_id));
  const aServir = d.lignes.filter((l) => (l.reste_a_servir ?? 0) > 0);
  const [saisies, setSaisies] = useState<Record<string, Saisie>>(() =>
    Object.fromEntries(
      aServir.map((l) => [
        l.id,
        {
          // Proposé : le reste, sans dépasser ce qu'il y a au magasin ; à numéros de série, on scanne
          quantite: l.mode_suivi === 'SERIE' ? '' : Math.min(l.reste_a_servir ?? 0, l.disponible_magasin) || '',
          emplacementId: null,
          lot: '',
          series: [],
        },
      ]),
    ),
  );
  const [active, setActive] = useState<string | null>(aServir[0]?.id ?? null);
  const [commentaire, setCommentaire] = useState('');
  const [code, setCode] = useState('');
  const [envoi, setEnvoi] = useState(false);
  const [erreur, setErreur] = useState<unknown>(null);
  const saisiesRef = useRef(saisies);
  saisiesRef.current = saisies;
  // Lignes déjà scannées : au premier scan, la quantité proposée est remplacée par ce qu'on scanne.
  const scannees = useRef(new Set<string>());

  const maj = (id: string, s: Partial<Saisie>) => {
    const n = { ...saisiesRef.current, [id]: { ...saisiesRef.current[id], ...s } };
    saisiesRef.current = n;
    setSaisies(n);
  };

  // Scan : un article de la demande -> + la quantité lue sur sa ligne ; un code inconnu -> n° de série de la ligne active.
  const lireCode = async (brut: string) => {
    const v = brut.trim();
    if (!v) return;
    try {
      const r = await api.get<LectureCode>(`/v1/catalogue/articles/par-code/${encodeURIComponent(v)}`);
      const l = aServir.find((x) => x.article_id === r.article.id);
      if (!l) {
        bip(false);
        notifications.show({ color: 'orange', message: `${r.article.reference} ne fait pas partie de cette demande.` });
        return;
      }
      setActive(l.id);
      if (l.mode_suivi !== 'SERIE') {
        const avant = scannees.current.has(l.id) ? Number(saisiesRef.current[l.id].quantite) || 0 : 0;
        scannees.current.add(l.id);
        const apres = avant + (r.quantite || 1);
        maj(l.id, { quantite: apres });
        if (apres > (l.reste_a_servir ?? 0)) {
          bip(false);
          notifications.show({ color: 'orange', message: `${l.reference} : ${qte(apres)} scanné(s), plus que le reste à servir (${qte(l.reste_a_servir)}).` });
          return;
        }
      }
      bip(true);
    } catch (e) {
      const l = aServir.find((x) => x.id === active);
      if (e instanceof ErreurApi && e.code === 'CODE_INCONNU' && l?.mode_suivi === 'SERIE') {
        const numero = v.toUpperCase();
        const s = saisiesRef.current[l.id];
        if (!s.series.includes(numero)) maj(l.id, { series: [...s.series, numero] });
        bip(true);
        return;
      }
      bip(false);
      notifications.show({ color: 'red', title: 'Code non reconnu', message: messageErreur(e) });
    }
  };
  useScanPourCetEcran((c) => void lireCode(c));

  const quantite = (l: LigneDemande) => (l.mode_suivi === 'SERIE' ? saisies[l.id].series.length : Number(saisies[l.id].quantite) || 0);

  const valider = async () => {
    setErreur(null);
    const lignes = aServir
      .filter((l) => quantite(l) > 0)
      .map((l) => {
        const s = saisies[l.id];
        return {
          ligne_id: l.id,
          quantite: quantite(l),
          emplacement_id: s.emplacementId || undefined,
          lot: s.lot.trim() || undefined,
          series: l.mode_suivi === 'SERIE' ? s.series : undefined,
        };
      });
    if (lignes.length === 0) return setErreur(new Error('Rien à servir : indiquez au moins une quantité.'));
    const trop = aServir.find((l) => quantite(l) > (l.reste_a_servir ?? 0));
    if (trop) return setErreur(new Error(`${trop.reference} : on ne peut pas servir plus que le reste (${qte(trop.reste_a_servir)}).`));
    setEnvoi(true);
    try {
      const r = await api.post<Demande & { bon_sortie: string; bon_sortie_id: string }>(`/v1/demandes/${d.id}/servir`, {
        commentaire: commentaire.trim() || undefined,
        lignes,
      });
      rafraichir();
      notifications.show({ color: 'green', title: 'Demande servie', message: `Bon de sortie ${r.bon_sortie} créé.` });
      naviguer(`/stock/bons/${r.bon_sortie_id}`);
    } catch (e) {
      setErreur(e);
    } finally {
      setEnvoi(false);
    }
  };

  return (
    <Box>
      <EnTetePage
        titre={`Servir ${d.numero}`}
        fil={[
          { libelle: 'Demandes', lien: '/demandes' },
          { libelle: d.numero },
        ]}
      />
      <Bloc
        titre={`${d.objet} — ${d.direction_code}, ${d.demandeur}`}
        actions={
          <TextInput
            w={280}
            leftSection={<IconBarcode size={18} />}
            placeholder="Scanner un article ou un n° de série"
            value={code}
            onChange={(e) => setCode(e.currentTarget.value)}
            onKeyDown={(e) => {
              if (e.key === 'Enter') {
                e.preventDefault();
                const v = code;
                setCode('');
                void lireCode(v);
              }
            }}
          />
        }
      >
        <Stack gap="sm">
          {aServir.map((l) => {
            const s = saisies[l.id];
            const q = quantite(l);
            const manque = q > l.disponible_magasin;
            return (
              <Paper
                key={l.id}
                p="md"
                radius="lg"
                onClick={() => setActive(l.id)}
                onFocusCapture={() => setActive(l.id)}
                style={{ background: 'var(--fond)', outline: active === l.id ? '2px solid var(--mantine-color-marque-5)' : 'none' }}
              >
                <Group justify="space-between" wrap="nowrap" mb="xs">
                  <Box miw={0}>
                    <Text fw={700}>{l.reference}</Text>
                    <Text size="sm" c="dimmed" lineClamp={1}>
                      {l.designation}
                    </Text>
                  </Box>
                  <Box ta="right">
                    <Text size="sm">
                      Reste à servir <b>{qte(l.reste_a_servir, l.unite)}</b>
                    </Text>
                    <Text size="xs" c={l.disponible_magasin < (l.reste_a_servir ?? 0) ? 'red' : 'dimmed'}>
                      Au magasin : {qte(l.disponible_magasin)}
                    </Text>
                  </Box>
                </Group>
                <Grid gap="sm">
                  {l.mode_suivi === 'SERIE' ? (
                    <Grid.Col span={12}>
                      <TagsInput
                        label={`Numéros de série (${s.series.length})`}
                        placeholder="Scannez chaque appareil"
                        value={s.series}
                        onChange={(v) => maj(l.id, { series: Array.from(new Set(v.map((x) => x.trim().toUpperCase()).filter(Boolean))) })}
                        splitChars={[',', ' ', ';']}
                      />
                    </Grid.Col>
                  ) : (
                    <Grid.Col span={{ base: 6, sm: 3 }}>
                      <NumberInput
                        label={`À servir (${l.unite})`}
                        min={0}
                        max={l.reste_a_servir ?? undefined}
                        decimalSeparator=","
                        value={s.quantite}
                        onChange={(v) => maj(l.id, { quantite: v === '' ? '' : Number(v) })}
                        error={manque ? 'Plus que le stock' : undefined}
                      />
                    </Grid.Col>
                  )}
                  {(emplacements.data?.length ?? 0) > 0 && (
                    <Grid.Col span={{ base: 6, sm: 3 }}>
                      <Select
                        label="Prendre dans"
                        placeholder="Automatique"
                        clearable
                        data={(emplacements.data ?? []).map((e) => ({ value: e.id, label: e.code }))}
                        value={s.emplacementId}
                        onChange={(v) => maj(l.id, { emplacementId: v })}
                      />
                    </Grid.Col>
                  )}
                  {l.mode_suivi === 'LOT' && (
                    <Grid.Col span={{ base: 6, sm: 3 }}>
                      <TextInput label="Lot (facultatif)" placeholder="Le plus ancien" value={s.lot} onChange={(e) => maj(l.id, { lot: e.currentTarget.value })} />
                    </Grid.Col>
                  )}
                </Grid>
              </Paper>
            );
          })}
        </Stack>
        <Textarea label="Commentaire (sur le bon de sortie)" mt="md" autosize minRows={2} value={commentaire} onChange={(e) => setCommentaire(e.currentTarget.value)} />
        <Text size="xs" c="dimmed" mt="xs">
          Mettez 0 sur une ligne pour la servir plus tard. Le reste pourra être servi ou clôturé ensuite.
        </Text>
      </Bloc>

      {erreur !== null && (
        <Alert color="red" icon={<IconAlertCircle />} radius="lg" mt="lg" title="Service impossible">
          {messageErreur(erreur)}
          {erreur instanceof ErreurApi && Object.values(erreur.champs).length > 0 && ` ${Object.values(erreur.champs).join(' ')}`}
        </Alert>
      )}
      <Group justify="space-between" mt="lg">
        <Button variant="subtle" color="gray" onClick={fermer}>
          Retour à la demande
        </Button>
        <Button size="md" leftSection={<IconPackageExport size={18} />} loading={envoi} onClick={() => void valider()}>
          Valider la sortie
        </Button>
      </Group>
    </Box>
  );
}
