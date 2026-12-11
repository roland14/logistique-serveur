import { Alert, Box, Button, Card, Center, Group, List, PasswordInput, Stack, Text, ThemeIcon, Title } from '@mantine/core';
import { notifications } from '@mantine/notifications';
import { IconAlertCircle, IconCheck, IconX } from '@tabler/icons-react';
import { useState, type FormEvent } from 'react';
import { useNavigate } from 'react-router';
import { messageErreur } from '@/api/client';
import { useAuth, useMoi } from '@/auth/AuthProvider';
import { EnTetePage } from '@/components/communs';
import { Logo } from '@/layout/Logo';

/** Mêmes règles que le serveur (MotDePasse::controlerRobustesse) : 8 caractères, une lettre, un chiffre. */
const REGLES = [
  { texte: 'Au moins 8 caractères', ok: (m: string) => m.length >= 8 },
  { texte: 'Au moins une lettre', ok: (m: string) => /\p{L}/u.test(m) },
  { texte: 'Au moins un chiffre', ok: (m: string) => /\d/.test(m) },
];

/**
 * Changement de mot de passe. Deux usages :
 *  - obligatoire à la première connexion (mot de passe provisoire donné par l'administrateur) : écran seul ;
 *  - volontaire, depuis le menu du compte : dans le cadre habituel.
 */
export function ChangerMotDePasse() {
  const moi = useMoi();
  const { changerMotDePasse, deconnecter } = useAuth();
  const naviguer = useNavigate();
  const oblige = moi.utilisateur.doit_changer_mdp;
  const [ancien, setAncien] = useState('');
  const [nouveau, setNouveau] = useState('');
  const [confirmation, setConfirmation] = useState('');
  const [erreur, setErreur] = useState<string | null>(null);
  const [envoi, setEnvoi] = useState(false);

  const reglesOk = REGLES.every((r) => r.ok(nouveau));
  const identiques = nouveau === confirmation;

  const soumettre = async (e: FormEvent) => {
    e.preventDefault();
    setErreur(null);
    if (!reglesOk) return setErreur('Le nouveau mot de passe ne respecte pas les règles.');
    if (!identiques) return setErreur('La confirmation ne correspond pas au nouveau mot de passe.');
    setEnvoi(true);
    try {
      await changerMotDePasse(ancien, nouveau);
      notifications.show({ color: 'green', title: 'Mot de passe changé', message: 'Vos autres appareils ont été déconnectés.' });
      naviguer('/', { replace: true });
    } catch (err) {
      setErreur(messageErreur(err));
    } finally {
      setEnvoi(false);
    }
  };

  const formulaire = (
    <Card maw={480} w="100%">
      <form onSubmit={soumettre}>
        <Stack>
          {oblige && (
            <Alert color="marque" radius="lg" title="Bienvenue">
              Votre mot de passe est provisoire. Choisissez-en un personnel pour continuer.
            </Alert>
          )}
          {erreur && (
            <Alert color="red" icon={<IconAlertCircle />} radius="lg">
              {erreur}
            </Alert>
          )}
          <PasswordInput
            label={oblige ? 'Mot de passe provisoire' : 'Mot de passe actuel'}
            autoComplete="current-password"
            required
            value={ancien}
            onChange={(e) => setAncien(e.currentTarget.value)}
          />
          <PasswordInput label="Nouveau mot de passe" autoComplete="new-password" required value={nouveau} onChange={(e) => setNouveau(e.currentTarget.value)} />
          <List spacing={4} size="sm" center>
            {REGLES.map((r) => (
              <List.Item
                key={r.texte}
                icon={
                  <ThemeIcon size={18} radius="xl" color={r.ok(nouveau) ? 'teal' : 'gray'} variant={r.ok(nouveau) ? 'filled' : 'light'}>
                    {r.ok(nouveau) ? <IconCheck size={12} /> : <IconX size={12} />}
                  </ThemeIcon>
                }
              >
                {r.texte}
              </List.Item>
            ))}
          </List>
          <PasswordInput
            label="Confirmer le nouveau mot de passe"
            autoComplete="new-password"
            required
            value={confirmation}
            onChange={(e) => setConfirmation(e.currentTarget.value)}
            error={confirmation && !identiques ? 'Les deux saisies sont différentes.' : undefined}
          />
          <Group justify="space-between" mt="sm">
            {oblige ? (
              <Button variant="subtle" color="gray" onClick={() => void deconnecter()}>
                Se déconnecter
              </Button>
            ) : (
              <Button variant="subtle" color="gray" onClick={() => naviguer(-1)}>
                Annuler
              </Button>
            )}
            <Button type="submit" loading={envoi}>
              Enregistrer
            </Button>
          </Group>
          <Text size="xs" c="dimmed">
            Après le changement, vos sessions ouvertes sur d'autres appareils sont fermées.
          </Text>
        </Stack>
      </form>
    </Card>
  );

  if (oblige) {
    return (
      <Center mih="100vh" p="md">
        <Stack align="center" w="100%" maw={480}>
          <Logo />
          <Title order={2} c="var(--texte)" ta="center">
            Choisissez votre mot de passe
          </Title>
          {formulaire}
        </Stack>
      </Center>
    );
  }

  return (
    <Box>
      <EnTetePage titre="Changer mon mot de passe" fil={[{ libelle: 'Mon profil', lien: '/profil' }]} />
      {formulaire}
    </Box>
  );
}
