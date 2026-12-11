import { Alert, Box, Button, Checkbox, Grid, Group, List, Modal, Select, SimpleGrid, Stack, Text, Textarea, TextInput } from '@mantine/core';
import { notifications } from '@mantine/notifications';
import { IconAlertCircle, IconBarcode, IconDeviceFloppy, IconInfoCircle } from '@tabler/icons-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { useNavigate } from 'react-router';
import { api, ErreurApi, messageErreur } from '@/api/client';
import { useMoi } from '@/auth/AuthProvider';
import { peut } from '@/auth/droits';
import { useSite } from '@/auth/SiteProvider';
import { ChampArticle } from '@/components/ChampArticle';
import { EnTetePage, EtatVide } from '@/components/communs';
import { Bloc } from '@/components/elements';
import { aujourdhui } from '@/format';
import { useScanPourCetEcran } from '@/scan/ScanContexte';
import { useDestinations, useDirections, useEmplacements, useRafraichirStock } from '../requetes';
import type { Bon, LectureCode, Transfert } from '../types';
import { LigneEditeur } from './LigneEditeur';
import { ajouter, bip, controler, versApi, type LigneSaisie, type ModeSaisie } from './lignes';

const NATURES_ENTREE = [
  { value: 'RECEPTION_FOURNISSEUR', label: 'Réception fournisseur' },
  { value: 'RETOUR_CHANTIER', label: 'Retour de chantier' },
  { value: 'RECUPERATION', label: 'Matériel récupéré (dépose)' },
  { value: 'STOCK_INITIAL', label: 'Stock initial' },
  { value: 'AUTRE_ENTREE', label: 'Autre entrée' },
];

const NATURES_SORTIE = [
  { value: 'SORTIE_DEMANDE', label: 'Sortie sur demande' },
  { value: 'CONSOMMATION_INTERNE', label: 'Consommation interne' },
  { value: 'REBUT', label: 'Mise au rebut' },
  { value: 'RETOUR_FOURNISSEUR', label: 'Retour au fournisseur' },
  { value: 'AUTRE_SORTIE', label: 'Autre sortie' },
];

const PARAMETRES: Record<ModeSaisie, { titre: string; permission: string; liste: string; libelleListe: string; envoyer: string }> = {
  entree: { titre: "Nouveau bon d'entrée", permission: 'stock.entree.saisir', liste: '/stock/entrees', libelleListe: 'Entrées', envoyer: "Valider l'entrée" },
  sortie: { titre: 'Nouveau bon de sortie', permission: 'stock.sortie.saisir', liste: '/stock/sorties', libelleListe: 'Sorties', envoyer: 'Valider la sortie' },
  transfert: {
    titre: 'Expédier un transfert',
    permission: 'stock.transfert.expedier',
    liste: '/stock/transferts',
    libelleListe: 'Transferts',
    envoyer: 'Expédier',
  },
};

type Entete = Record<string, string | boolean>;

interface Brouillon {
  siteId: string | null;
  entete: Entete;
  lignes: LigneSaisie[];
}

function enteteVide(mode: ModeSaisie): Entete {
  if (mode === 'entree') return { nature: 'RECEPTION_FOURNISSEUR', date: aujourdhui(), fournisseur: '', numero_bl: '', reference_externe: '', projet: '', commentaire: '' };
  if (mode === 'sortie')
    return { nature: 'SORTIE_DEMANDE', date: aujourdhui(), direction_id: '', demandeur: '', beneficiaire: '', projet: '', commentaire: '', ignorer_reservations: false };
  return { site_arrivee_id: '', date: aujourdhui(), transporteur: '', vehicule: '', chauffeur: '', commentaire: '', ignorer_reservations: false };
}

/**
 * Saisie d'un mouvement (entrée, sortie ou expédition de transfert), pensée pour la douchette :
 * on scanne, chaque lecture ajoute l'article (ou un carton) ; le brouillon est gardé sur l'appareil jusqu'à l'envoi.
 */
export function FormulaireMouvement({ mode }: { mode: ModeSaisie }) {
  const p = PARAMETRES[mode];
  const moi = useMoi();
  const site = useSite();
  const naviguer = useNavigate();
  const rafraichir = useRafraichirStock();
  const cleBrouillon = `logistique.brouillon.${mode}.${moi.utilisateur.id}`;

  const sitesPermis = site.sites.filter((s) => peut(moi, p.permission, s.id));
  const brouillonInitial = useMemo<Brouillon | null>(() => {
    try {
      const b = localStorage.getItem(cleBrouillon);
      return b ? (JSON.parse(b) as Brouillon) : null;
    } catch {
      return null;
    }
  }, [cleBrouillon]);

  const [siteId, setSiteId] = useState<string | null>(
    () =>
      brouillonInitial?.siteId ??
      (site.siteId && sitesPermis.some((s) => s.id === site.siteId) ? site.siteId : (sitesPermis[0]?.id ?? null)),
  );
  const [entete, setEntete] = useState<Entete>(() => brouillonInitial?.entete ?? enteteVide(mode));
  const [lignes, setLignes] = useState<LigneSaisie[]>(() => brouillonInitial?.lignes ?? []);
  const [active, setActive] = useState<string | null>(null);
  const [repris, setRepris] = useState(!!brouillonInitial?.lignes?.length);
  const [code, setCode] = useState('');
  const [envoi, setEnvoi] = useState(false);
  const [erreur, setErreur] = useState<ErreurApi | Error | null>(null);
  const [verifier, setVerifier] = useState(false);
  const [doublon, setDoublon] = useState<string | null>(null);
  const champCode = useRef<HTMLInputElement>(null);
  // Lignes à jour même entre deux rendus : deux scans très rapides ne doivent pas s'écraser.
  const lignesRef = useRef(lignes);
  lignesRef.current = lignes;
  const ajouterArticle = (a: Parameters<typeof ajouter>[1], k: Parameters<typeof ajouter>[2]) => {
    const res = ajouter(lignesRef.current, a, k);
    lignesRef.current = res.lignes;
    setLignes(res.lignes);
    setActive(res.cle);
  };

  const emplacements = useEmplacements(siteId, peut(moi, 'stock.consulter', siteId));
  const directions = useDirections();
  const destinations = useDestinations(mode === 'transfert');

  // Brouillon gardé à chaque changement
  useEffect(() => {
    try {
      if (lignes.length === 0) localStorage.removeItem(cleBrouillon);
      else localStorage.setItem(cleBrouillon, JSON.stringify({ siteId, entete, lignes } satisfies Brouillon));
    } catch {
      // stockage indisponible
    }
  }, [cleBrouillon, siteId, entete, lignes]);

  const champ = (nom: string) => ({
    value: String(entete[nom] ?? ''),
    onChange: (e: { currentTarget: { value: string } }) => setEntete((x) => ({ ...x, [nom]: e.currentTarget.value })),
  });

  // ------------------------------------------------------------ lecture d'un code
  const lireCode = async (brut: string) => {
    const valeur = brut.trim();
    if (!valeur) return;
    const ligneActive = lignesRef.current.find((l) => l.cle === active);
    try {
      const r = await api.get<LectureCode>(`/v1/catalogue/articles/par-code/${encodeURIComponent(valeur)}`);
      ajouterArticle(r.article, r.conditionnement);
      bip(true);
    } catch (e) {
      // Code inconnu alors qu'une ligne à numéros de série est active : c'est un numéro de série.
      if (e instanceof ErreurApi && e.code === 'CODE_INCONNU' && ligneActive?.article.mode_suivi === 'SERIE') {
        const numero = valeur.toUpperCase();
        if (ligneActive.series.includes(numero)) {
          bip(false);
          notifications.show({ color: 'orange', message: `${numero} est déjà sur la ligne.` });
        } else {
          setLignes((ls) => ls.map((l) => (l.cle === ligneActive.cle ? { ...l, series: [...l.series, numero] } : l)));
          bip(true);
        }
        return;
      }
      bip(false);
      notifications.show({ color: 'red', title: 'Code non reconnu', message: messageErreur(e) });
    }
  };
  useScanPourCetEcran((c) => void lireCode(c));

  // ------------------------------------------------------------ envoi
  const envoyer = async (confirmerDoublon = false) => {
    setVerifier(true);
    setErreur(null);
    if (!siteId) return setErreur(new Error('Choisissez le site.'));
    if (lignes.length === 0) return setErreur(new Error('Ajoutez au moins un article.'));
    if (mode === 'transfert' && !entete.site_arrivee_id) return setErreur(new Error('Choisissez le site de destination.'));
    if (lignes.some((l) => controler(l, mode))) return setErreur(new Error('Certaines lignes sont incomplètes (en rouge).'));

    const corpsLignes = lignes.map((l) => versApi(l, mode));
    const texte = (nom: string) => (String(entete[nom] ?? '').trim() || undefined);
    setEnvoi(true);
    try {
      if (mode === 'transfert') {
        const t = await api.post<Transfert>('/v1/stock/transferts', {
          site_depart_id: siteId,
          site_arrivee_id: entete.site_arrivee_id,
          date_expedition: texte('date'),
          transporteur: texte('transporteur'),
          vehicule: texte('vehicule'),
          chauffeur: texte('chauffeur'),
          commentaire: texte('commentaire'),
          ignorer_reservations: entete.ignorer_reservations || undefined,
          lignes: corpsLignes,
        });
        terminer(`Transfert ${t.numero} expédié.`, `/stock/transferts/${t.id}`);
      } else {
        const b = await api.post<Bon>(mode === 'entree' ? '/v1/stock/entrees' : '/v1/stock/sorties', {
          site_id: siteId,
          nature: texte('nature'),
          date_piece: texte('date'),
          fournisseur: texte('fournisseur'),
          numero_bl: texte('numero_bl'),
          reference_externe: texte('reference_externe'),
          direction_id: texte('direction_id'),
          demandeur: texte('demandeur'),
          beneficiaire: texte('beneficiaire'),
          projet: texte('projet'),
          commentaire: texte('commentaire'),
          ignorer_reservations: mode === 'sortie' ? entete.ignorer_reservations || undefined : undefined,
          confirmer_doublon: confirmerDoublon || undefined,
          lignes: corpsLignes,
        });
        terminer(`Bon ${b.numero} enregistré.`, `/stock/bons/${b.id}`);
      }
    } catch (e) {
      if (e instanceof ErreurApi && e.code === 'DOUBLON_PROBABLE') setDoublon(e.message);
      else setErreur(e as Error);
    } finally {
      setEnvoi(false);
    }
  };

  const terminer = (message: string, lien: string) => {
    try {
      localStorage.removeItem(cleBrouillon);
    } catch {
      // rien
    }
    setLignes([]);
    rafraichir();
    notifications.show({ color: 'green', title: 'Enregistré', message });
    naviguer(lien, { replace: true });
  };

  const toutEffacer = () => {
    setLignes([]);
    setEntete(enteteVide(mode));
    setRepris(false);
    setVerifier(false);
    setErreur(null);
  };

  if (sitesPermis.length === 0) {
    return <EtatVide titre="Saisie non autorisée" texte="Vous n'avez ce droit sur aucun site." />;
  }

  const erreursChamps = erreur instanceof ErreurApi ? Object.entries(erreur.champs) : [];

  return (
    <Box>
      <EnTetePage titre={p.titre} fil={[{ libelle: 'Stock', lien: '/stock' }, { libelle: p.libelleListe, lien: p.liste }]} />

      {repris && (
        <Alert color="blue" icon={<IconInfoCircle />} radius="lg" mb="lg" withCloseButton onClose={() => setRepris(false)}>
          <Group justify="space-between" gap="xs">
            <Text size="sm">Saisie non terminée reprise ({lignes.length} ligne(s)).</Text>
            <Button size="xs" variant="subtle" color="red" onClick={toutEffacer}>
              Tout effacer
            </Button>
          </Group>
        </Alert>
      )}

      <Grid gap="lg">
        <Grid.Col span={{ base: 12, lg: 4 }} order={{ base: 2, lg: 2 }}>
          <Bloc titre={mode === 'transfert' ? 'Expédition' : 'Bon'}>
            <Stack gap="sm">
              <Select
                label={mode === 'transfert' ? 'Site de départ' : 'Site'}
                data={sitesPermis.map((s) => ({ value: s.id, label: `${s.code} — ${s.nom}` }))}
                value={siteId}
                onChange={(v) => {
                  setSiteId(v);
                  setLignes((ls) => ls.map((l) => ({ ...l, emplacementId: null })));
                }}
                allowDeselect={false}
                disabled={sitesPermis.length === 1}
              />
              {mode === 'transfert' && (
                <Select
                  label="Site de destination"
                  required
                  searchable
                  data={(destinations.data ?? []).filter((s) => s.id !== siteId).map((s) => ({ value: s.id, label: `${s.code} — ${s.nom}` }))}
                  value={String(entete.site_arrivee_id || '') || null}
                  onChange={(v) => setEntete((x) => ({ ...x, site_arrivee_id: v ?? '' }))}
                />
              )}
              {mode !== 'transfert' && (
                <Select
                  label="Nature"
                  data={mode === 'entree' ? NATURES_ENTREE : NATURES_SORTIE}
                  value={String(entete.nature)}
                  onChange={(v) => setEntete((x) => ({ ...x, nature: v ?? '' }))}
                  allowDeselect={false}
                />
              )}
              <TextInput type="date" label="Date" max={aujourdhui()} {...champ('date')} />

              {mode === 'entree' && (
                <SimpleGrid cols={2} spacing="sm">
                  <TextInput label="Fournisseur / provenance" {...champ('fournisseur')} />
                  <TextInput label="N° de BL" {...champ('numero_bl')} />
                </SimpleGrid>
              )}
              {mode === 'sortie' && (
                <>
                  <Select
                    label="Direction"
                    searchable
                    clearable
                    data={(directions.data ?? []).map((d) => ({ value: d.id, label: d.nom }))}
                    value={String(entete.direction_id || '') || null}
                    onChange={(v) => setEntete((x) => ({ ...x, direction_id: v ?? '' }))}
                  />
                  <SimpleGrid cols={2} spacing="sm">
                    <TextInput label="Demandeur" {...champ('demandeur')} />
                    <TextInput label="Bénéficiaire" {...champ('beneficiaire')} />
                  </SimpleGrid>
                </>
              )}
              {mode === 'transfert' && (
                <>
                  <TextInput label="Transporteur" {...champ('transporteur')} />
                  <SimpleGrid cols={2} spacing="sm">
                    <TextInput label="Véhicule" placeholder="Immatriculation" {...champ('vehicule')} />
                    <TextInput label="Chauffeur" {...champ('chauffeur')} />
                  </SimpleGrid>
                </>
              )}
              {mode !== 'transfert' && <TextInput label="Projet / chantier" {...champ('projet')} />}
              {mode === 'entree' && <TextInput label="Référence (commande, dossier…)" {...champ('reference_externe')} />}
              <Textarea label="Commentaire" autosize minRows={2} {...champ('commentaire')} />
              {mode !== 'entree' && peut(moi, 'stock.reservations.ignorer', siteId) && (
                <Checkbox
                  label="Prendre aussi le stock réservé pour d'autres demandes"
                  checked={!!entete.ignorer_reservations}
                  onChange={(e) => setEntete((x) => ({ ...x, ignorer_reservations: e.currentTarget.checked }))}
                />
              )}
            </Stack>
          </Bloc>
        </Grid.Col>

        <Grid.Col span={{ base: 12, lg: 8 }} order={{ base: 1, lg: 1 }}>
          <Bloc titre={`Articles (${lignes.length})`}>
            <SimpleGrid cols={{ base: 1, sm: 2 }} spacing="sm" mb="md">
              <TextInput
                ref={champCode}
                size="md"
                autoFocus
                leftSection={<IconBarcode size={18} />}
                placeholder="Scanner ou taper un code, puis Entrée"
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
              <ChampArticle
                surChoix={(a) => {
                  ajouterArticle(a, null);
                  champCode.current?.focus();
                }}
              />
            </SimpleGrid>

            {lignes.length === 0 ? (
              <Text c="dimmed" size="sm" ta="center" py="xl">
                Scannez les articles (étiquette, code-barres, carton) ou cherchez-les par leur nom.
              </Text>
            ) : (
              <Stack gap="sm">
                {lignes.map((l, i) => (
                  <LigneEditeur
                    key={l.cle}
                    ligne={l}
                    numero={i + 1}
                    mode={mode}
                    siteId={siteId}
                    emplacements={emplacements.data ?? []}
                    active={active === l.cle}
                    activer={() => setActive(l.cle)}
                    modifier={(n) => setLignes((ls) => ls.map((x) => (x.cle === n.cle ? n : x)))}
                    retirer={() => setLignes((ls) => ls.filter((x) => x.cle !== l.cle))}
                    afficherErreur={verifier}
                  />
                ))}
              </Stack>
            )}
          </Bloc>
        </Grid.Col>
      </Grid>

      {erreur && (
        <Alert color="red" icon={<IconAlertCircle />} radius="lg" mt="lg" title="Enregistrement impossible">
          <Text size="sm">{erreur.message}</Text>
          {erreursChamps.length > 0 && (
            <List size="sm" mt="xs">
              {erreursChamps.map(([c, m]) => {
                const n = /^lignes\.(\d+)\./.exec(c);
                return <List.Item key={c}>{n ? `Ligne ${Number(n[1]) + 1} : ${m}` : m}</List.Item>;
              })}
            </List>
          )}
        </Alert>
      )}

      <Group justify="space-between" mt="lg">
        <Button variant="subtle" color="gray" onClick={() => naviguer(p.liste)}>
          Quitter (le brouillon est gardé)
        </Button>
        <Button size="md" leftSection={<IconDeviceFloppy size={18} />} loading={envoi} onClick={() => void envoyer()} disabled={lignes.length === 0}>
          {p.envoyer}
        </Button>
      </Group>

      <Modal opened={doublon !== null} onClose={() => setDoublon(null)} title="Doublon possible" centered radius="xl">
        <Text size="sm" mb="lg">
          {doublon}
        </Text>
        <Group justify="flex-end">
          <Button variant="subtle" color="gray" onClick={() => setDoublon(null)}>
            Vérifier d'abord
          </Button>
          <Button
            onClick={() => {
              setDoublon(null);
              void envoyer(true);
            }}
          >
            Ce n'est pas un doublon, enregistrer
          </Button>
        </Group>
      </Modal>
    </Box>
  );
}
