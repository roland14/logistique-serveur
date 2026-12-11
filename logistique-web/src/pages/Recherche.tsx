import { ActionIcon, Badge, Box, Card, Group, Stack, Text, TextInput, UnstyledButton } from '@mantine/core';
import { IconCamera, IconSearch } from '@tabler/icons-react';
import { useEffect, useState } from 'react';
import { useNavigate, useOutletContext, useSearchParams } from 'react-router';
import { useRecherche } from '@/api/requetes';
import type { ResultatRecherche } from '@/api/types';
import { useSite } from '@/auth/SiteProvider';
import { Chargement, EnTetePage, ErreurChargement, EtatVide } from '@/components/communs';
import type { ContexteCoquille } from '@/layout/Coquille';

const TYPES: Record<ResultatRecherche['type'], { libelle: string; couleur: string }> = {
  article: { libelle: 'Article', couleur: 'marque' },
  serie: { libelle: 'N° de série', couleur: 'grape' },
  bon: { libelle: 'Bon', couleur: 'cyan' },
  transfert: { libelle: 'Transfert', couleur: 'teal' },
  demande: { libelle: 'Demande', couleur: 'orange' },
  commande: { libelle: 'Commande', couleur: 'indigo' },
  demande_achat: { libelle: "Demande d'achat", couleur: 'pink' },
  vehicule: { libelle: 'Véhicule', couleur: 'lime' },
};

/** Résultats de la recherche universelle (et écran de recherche du téléphone). */
export function Recherche() {
  const [params, setParams] = useSearchParams();
  const q = params.get('q') ?? '';
  const [texte, setTexte] = useState(q);
  const { siteId } = useSite();
  const resultat = useRecherche(q, siteId);
  const naviguer = useNavigate();
  const { ouvrirCamera } = useOutletContext<ContexteCoquille>();

  useEffect(() => setTexte(q), [q]);

  const valider = () => {
    const v = texte.trim();
    if (v.length >= 2) setParams({ q: v });
  };

  return (
    <Box>
      <EnTetePage titre="Rechercher" fil={[{ libelle: 'Accueil', lien: '/' }]} />
      <TextInput
        size="lg"
        radius="xl"
        mb="lg"
        autoFocus={!q}
        placeholder="Référence, code-barres, n° de série, n° de bon, immatriculation…"
        leftSection={<IconSearch size={20} />}
        rightSection={
          <ActionIcon variant="light" radius="xl" size="lg" onClick={ouvrirCamera} aria-label="Scanner">
            <IconCamera size={20} />
          </ActionIcon>
        }
        value={texte}
        onChange={(e) => setTexte(e.currentTarget.value)}
        onKeyDown={(e) => e.key === 'Enter' && valider()}
      />

      {q.length < 2 ? (
        <EtatVide
          titre="Que cherchez-vous ?"
          texte="Tapez au moins 2 caractères, ou scannez une étiquette : article, carton, numéro de série, bon, demande, commande ou véhicule."
          icone={<IconSearch size={40} stroke={1.5} />}
        />
      ) : resultat.isError ? (
        <ErreurChargement erreur={resultat.error} reessayer={() => void resultat.refetch()} />
      ) : resultat.isLoading ? (
        <Chargement texte="Recherche…" />
      ) : !resultat.data || resultat.data.resultats.length === 0 ? (
        <EtatVide titre={`Rien trouvé pour « ${q} »`} texte="Vérifiez l'orthographe, ou essayez avec une partie de la référence ou du numéro." />
      ) : (
        <Card p={0}>
          <Stack gap={0}>
            {resultat.data.resultats.map((r) => (
              <UnstyledButton key={`${r.type}-${r.id}`} onClick={() => naviguer(r.lien)} p="md" style={{ borderBottom: '1px solid var(--bordure)' }}>
                <Group wrap="nowrap" gap="md">
                  <Badge color={TYPES[r.type].couleur} variant="light" w={{ base: 100, sm: 130 }} style={{ flexShrink: 0 }}>
                    {TYPES[r.type].libelle}
                  </Badge>
                  <Box miw={0}>
                    <Text fw={700} c="var(--texte)">
                      {r.titre}
                    </Text>
                    <Text size="sm" c="dimmed" lineClamp={1}>
                      {r.detail}
                    </Text>
                  </Box>
                </Group>
              </UnstyledButton>
            ))}
          </Stack>
        </Card>
      )}
    </Box>
  );
}
