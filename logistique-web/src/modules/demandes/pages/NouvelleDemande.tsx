import { ActionIcon, Alert, Box, Button, Grid, Group, List, NumberInput, Paper, SegmentedControl, Select, Stack, Text, Textarea, TextInput } from '@mantine/core';
import { notifications } from '@mantine/notifications';
import { IconAlertCircle, IconBarcode, IconSend, IconTrash } from '@tabler/icons-react';
import { useEffect, useRef, useState } from 'react';
import { useNavigate } from 'react-router';
import { api, ErreurApi, messageErreur } from '@/api/client';
import { useMoi } from '@/auth/AuthProvider';
import { peut } from '@/auth/droits';
import { useSite } from '@/auth/SiteProvider';
import { ChampArticle } from '@/components/ChampArticle';
import { EnTetePage, EtatVide } from '@/components/communs';
import { Bloc } from '@/components/elements';
import { aujourdhui, qte } from '@/format';
import { useScanPourCetEcran } from '@/scan/ScanContexte';
import { useDirections, useDisponible } from '../../stock/requetes';
import type { ArticleResume, LectureCode } from '../../stock/types';
import { bip } from '../../stock/saisie/lignes';
import { useRafraichirDemandes } from '../requetes';
import type { Demande } from '../types';

interface Ligne {
  cle: string;
  article: Pick<ArticleResume, 'id' | 'reference' | 'designation'> & { unite: string };
  quantite: number | '';
  commentaire: string;
}

interface Brouillon {
  siteId: string | null;
  entete: Record<string, string>;
  lignes: Ligne[];
}

/** Nouvelle demande de matériel : pour qui, pour quoi, et la liste des articles (recherche ou scan). */
export function NouvelleDemande() {
  const moi = useMoi();
  const site = useSite();
  const naviguer = useNavigate();
  const rafraichir = useRafraichirDemandes();
  const directions = useDirections();
  const cle = `logistique.brouillon.demande.${moi.utilisateur.id}`;
  const sitesPermis = site.sites.filter((s) => peut(moi, 'demandes.saisir', s.id));

  const initial = (() => {
    try {
      const b = localStorage.getItem(cle);
      return b ? (JSON.parse(b) as Brouillon) : null;
    } catch {
      return null;
    }
  })();
  const [siteId, setSiteId] = useState<string | null>(
    initial?.siteId ?? (site.siteId && sitesPermis.some((s) => s.id === site.siteId) ? site.siteId : (sitesPermis[0]?.id ?? null)),
  );
  const [entete, setEntete] = useState<Record<string, string>>(
    () =>
      initial?.entete ?? {
        direction_id: '',
        demandeur: moi.utilisateur.nom_complet,
        service: '',
        objet: '',
        priorite: 'NORMALE',
        date_souhaitee: '',
        commentaire: '',
      },
  );
  const [lignes, setLignes] = useState<Ligne[]>(initial?.lignes ?? []);
  const [code, setCode] = useState('');
  const [envoi, setEnvoi] = useState(false);
  const [erreur, setErreur] = useState<ErreurApi | Error | null>(null);
  const lignesRef = useRef(lignes);
  lignesRef.current = lignes;

  useEffect(() => {
    try {
      if (lignes.length === 0 && !entete.objet) localStorage.removeItem(cle);
      else localStorage.setItem(cle, JSON.stringify({ siteId, entete, lignes } satisfies Brouillon));
    } catch {
      // rien
    }
  }, [cle, siteId, entete, lignes]);

  const ajouter = (a: Pick<ArticleResume, 'id' | 'reference' | 'designation'> & { unite: string }, quantite = 1) => {
    const ls = lignesRef.current;
    const existante = ls.find((l) => l.article.id === a.id);
    const nouvelles = existante
      ? ls.map((l) => (l === existante ? { ...l, quantite: (Number(l.quantite) || 0) + quantite } : l))
      : [...ls, { cle: `${a.id}-${Date.now()}`, article: a, quantite, commentaire: '' }];
    lignesRef.current = nouvelles;
    setLignes(nouvelles);
  };

  const lireCode = async (brut: string) => {
    const v = brut.trim();
    if (!v) return;
    try {
      const r = await api.get<LectureCode>(`/v1/catalogue/articles/par-code/${encodeURIComponent(v)}`);
      ajouter({ id: r.article.id, reference: r.article.reference, designation: r.article.designation, unite: r.article.unite.code }, r.quantite || 1);
      bip(true);
    } catch (e) {
      bip(false);
      notifications.show({ color: 'red', title: 'Code non reconnu', message: messageErreur(e) });
    }
  };
  useScanPourCetEcran((c) => void lireCode(c));

  const champ = (nom: string) => ({
    value: entete[nom] ?? '',
    onChange: (e: { currentTarget: { value: string } }) => setEntete((x) => ({ ...x, [nom]: e.currentTarget.value })),
  });

  const envoyer = async () => {
    setErreur(null);
    if (!siteId) return setErreur(new Error('Choisissez le magasin.'));
    if (!entete.direction_id) return setErreur(new Error('Choisissez la direction.'));
    if (entete.objet.trim().length < 3) return setErreur(new Error("Précisez l'objet de la demande."));
    if (lignes.length === 0) return setErreur(new Error('Ajoutez au moins un article.'));
    if (lignes.some((l) => !(Number(l.quantite) > 0))) return setErreur(new Error('Chaque ligne doit avoir une quantité.'));
    setEnvoi(true);
    try {
      const d = await api.post<Demande>('/v1/demandes', {
        site_id: siteId,
        direction_id: entete.direction_id,
        demandeur: entete.demandeur.trim(),
        service: entete.service.trim() || undefined,
        objet: entete.objet.trim(),
        priorite: entete.priorite,
        date_souhaitee: entete.date_souhaitee || undefined,
        canal: peut(moi, 'stock.sortie.saisir', siteId) ? 'MAGASIN' : 'DIRECTION',
        commentaire: entete.commentaire.trim() || undefined,
        lignes: lignes.map((l) => ({ article_id: l.article.id, quantite: Number(l.quantite), commentaire: l.commentaire.trim() || undefined })),
      });
      try {
        localStorage.removeItem(cle);
      } catch {
        // rien
      }
      rafraichir();
      notifications.show({ color: 'green', title: 'Demande envoyée', message: `${d.numero} attend maintenant l'approbation.` });
      naviguer(`/demandes/${d.id}`, { replace: true });
    } catch (e) {
      setErreur(e as Error);
    } finally {
      setEnvoi(false);
    }
  };

  if (sitesPermis.length === 0) return <EtatVide titre="Saisie non autorisée" texte="Vous ne pouvez saisir de demande sur aucun site." />;
  const champsErreur = erreur instanceof ErreurApi ? Object.entries(erreur.champs) : [];

  return (
    <Box>
      <EnTetePage titre="Nouvelle demande" fil={[{ libelle: 'Demandes', lien: '/demandes' }]} />
      <Grid gap="lg">
        <Grid.Col span={{ base: 12, lg: 5 }}>
          <Bloc titre="La demande">
            <Stack gap="sm">
              <Select
                label="Magasin qui fournit"
                data={sitesPermis.map((s) => ({ value: s.id, label: `${s.code} — ${s.nom}` }))}
                value={siteId}
                onChange={setSiteId}
                allowDeselect={false}
                disabled={sitesPermis.length === 1}
              />
              <Select
                label="Direction"
                required
                searchable
                data={(directions.data ?? []).map((d) => ({ value: d.id, label: d.nom }))}
                value={entete.direction_id || null}
                onChange={(v) => setEntete((x) => ({ ...x, direction_id: v ?? '' }))}
              />
              <Group grow>
                <TextInput label="Demandeur" required {...champ('demandeur')} />
                <TextInput label="Service / équipe" {...champ('service')} />
              </Group>
              <TextInput label="Objet" required placeholder="ex. Raccordement abonnés quartier Moungali" {...champ('objet')} />
              <Group grow align="flex-end">
                <Box>
                  <Text size="sm" fw={500} mb={4}>
                    Priorité
                  </Text>
                  <SegmentedControl
                    fullWidth
                    value={entete.priorite}
                    onChange={(v) => setEntete((x) => ({ ...x, priorite: v }))}
                    data={[
                      { value: 'NORMALE', label: 'Normale' },
                      { value: 'URGENTE', label: 'Urgente' },
                    ]}
                    color={entete.priorite === 'URGENTE' ? 'red' : undefined}
                  />
                </Box>
                <TextInput type="date" label="Souhaitée pour le" min={aujourdhui()} {...champ('date_souhaitee')} />
              </Group>
              <Textarea label="Commentaire" autosize minRows={2} {...champ('commentaire')} />
            </Stack>
          </Bloc>
        </Grid.Col>

        <Grid.Col span={{ base: 12, lg: 7 }}>
          <Bloc titre={`Articles demandés (${lignes.length})`}>
            <Grid gap="sm" mb="md">
              <Grid.Col span={{ base: 12, sm: 6 }}>
                <ChampArticle surChoix={(a) => ajouter({ id: a.id, reference: a.reference, designation: a.designation, unite: a.unite.code })} />
              </Grid.Col>
              <Grid.Col span={{ base: 12, sm: 6 }}>
                <TextInput
                  leftSection={<IconBarcode size={18} />}
                  placeholder="Ou scanner une étiquette"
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
              </Grid.Col>
            </Grid>
            {lignes.length === 0 ? (
              <Text c="dimmed" size="sm" ta="center" py="xl">
                Cherchez les articles par leur nom ou leur référence.
              </Text>
            ) : (
              <Stack gap="sm">
                {lignes.map((l, i) => (
                  <LigneDemandee
                    key={l.cle}
                    numero={i + 1}
                    ligne={l}
                    siteId={siteId}
                    voitStock={peut(moi, 'stock.consulter', siteId)}
                    modifier={(n) => setLignes((ls) => ls.map((x) => (x.cle === n.cle ? n : x)))}
                    retirer={() => setLignes((ls) => ls.filter((x) => x.cle !== l.cle))}
                  />
                ))}
              </Stack>
            )}
          </Bloc>
        </Grid.Col>
      </Grid>

      {erreur && (
        <Alert color="red" icon={<IconAlertCircle />} radius="lg" mt="lg" title="Envoi impossible">
          <Text size="sm">{erreur.message}</Text>
          {champsErreur.length > 0 && (
            <List size="sm" mt="xs">
              {champsErreur.map(([c, m]) => (
                <List.Item key={c}>{m}</List.Item>
              ))}
            </List>
          )}
        </Alert>
      )}
      <Group justify="space-between" mt="lg">
        <Button variant="subtle" color="gray" onClick={() => naviguer('/demandes')}>
          Quitter (le brouillon est gardé)
        </Button>
        <Button size="md" leftSection={<IconSend size={18} />} loading={envoi} disabled={lignes.length === 0} onClick={() => void envoyer()}>
          Envoyer la demande
        </Button>
      </Group>
    </Box>
  );
}

function LigneDemandee({
  numero,
  ligne: l,
  siteId,
  voitStock,
  modifier,
  retirer,
}: {
  numero: number;
  ligne: Ligne;
  siteId: string | null;
  voitStock: boolean;
  modifier: (l: Ligne) => void;
  retirer: () => void;
}) {
  const dispo = useDisponible(voitStock ? l.article.id : null, siteId);
  const ici = dispo.data?.sites.find((s) => s.site_id === siteId);
  return (
    <Paper p="sm" radius="lg" style={{ background: 'var(--fond)' }}>
      <Group justify="space-between" wrap="nowrap" align="flex-start">
        <Box miw={0}>
          <Text fw={700} size="sm">
            {numero}. {l.article.reference}
          </Text>
          <Text size="xs" c="dimmed" lineClamp={1}>
            {l.article.designation}
          </Text>
        </Box>
        <ActionIcon variant="subtle" color="red" onClick={retirer} aria-label="Retirer">
          <IconTrash size={16} />
        </ActionIcon>
      </Group>
      <Grid gap="sm" mt={6}>
        <Grid.Col span={{ base: 5, sm: 3 }}>
          <NumberInput
            size="sm"
            label={`Quantité (${l.article.unite})`}
            min={0}
            decimalSeparator=","
            value={l.quantite}
            onChange={(v) => modifier({ ...l, quantite: v === '' ? '' : Number(v) })}
          />
        </Grid.Col>
        <Grid.Col span={{ base: 7, sm: 9 }}>
          <TextInput size="sm" label="Précision (facultatif)" value={l.commentaire} onChange={(e) => modifier({ ...l, commentaire: e.currentTarget.value })} />
        </Grid.Col>
      </Grid>
      {voitStock && dispo.data && (
        <Text size="xs" c={!ici || ici.disponible < (Number(l.quantite) || 0) ? 'orange' : 'dimmed'} mt={4}>
          Disponible au magasin : {qte(ici?.disponible ?? 0, l.article.unite)}
        </Text>
      )}
    </Paper>
  );
}
