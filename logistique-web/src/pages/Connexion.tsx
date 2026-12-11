import { Alert, Box, Button, Center, Flex, PasswordInput, Stack, Text, TextInput, Title } from '@mantine/core';
import { IconAlertCircle, IconInfoCircle } from '@tabler/icons-react';
import { useState, type FormEvent } from 'react';
import { Navigate, useLocation } from 'react-router';
import { ErreurApi, messageErreur } from '@/api/client';
import { useAuth } from '@/auth/AuthProvider';
import { Logo } from '@/layout/Logo';

export function Connexion() {
  const { etat, connecter, raison } = useAuth();
  const lieu = useLocation();
  const [identifiant, setIdentifiant] = useState('');
  const [motDePasse, setMotDePasse] = useState('');
  const [erreur, setErreur] = useState<string | null>(null);
  const [envoi, setEnvoi] = useState(false);

  if (etat === 'connecte') {
    const retour = (lieu.state as { retour?: string } | null)?.retour ?? '/';
    return <Navigate to={retour} replace />;
  }

  const soumettre = async (e: FormEvent) => {
    e.preventDefault();
    setErreur(null);
    setEnvoi(true);
    try {
      await connecter(identifiant.trim(), motDePasse);
    } catch (err) {
      setErreur(err instanceof ErreurApi && err.statut === 422 ? 'Saisissez votre identifiant et votre mot de passe.' : messageErreur(err));
      setMotDePasse('');
    } finally {
      setEnvoi(false);
    }
  };

  return (
    <Flex mih="100vh" bg="var(--carte)">
      <Center flex={1} p="xl">
        <Box w="100%" maw={420}>
          <Box mb={48}>
            <Logo taille={22} />
          </Box>
          <Title order={1} fz={36} c="var(--texte)" mb={6}>
            Connexion
          </Title>
          <Text c="var(--texte-doux)" mb="xl">
            Saisissez votre identifiant et votre mot de passe.
          </Text>

          <form onSubmit={soumettre}>
            <Stack gap="md">
              {raison && (
                <Alert color="blue" icon={<IconInfoCircle />} radius="lg">
                  {raison}
                </Alert>
              )}
              {erreur && (
                <Alert color="red" icon={<IconAlertCircle />} radius="lg">
                  {erreur}
                </Alert>
              )}
              <TextInput
                label="Identifiant ou e-mail"
                placeholder="ex. jmabiala"
                size="lg"
                radius="lg"
                autoComplete="username"
                autoCapitalize="none"
                autoFocus
                required
                value={identifiant}
                onChange={(e) => setIdentifiant(e.currentTarget.value)}
              />
              <PasswordInput
                label="Mot de passe"
                placeholder="Votre mot de passe"
                size="lg"
                radius="lg"
                autoComplete="current-password"
                required
                value={motDePasse}
                onChange={(e) => setMotDePasse(e.currentTarget.value)}
              />
              <Button type="submit" size="lg" radius="lg" loading={envoi} fullWidth mt="sm">
                Se connecter
              </Button>
              <Text size="sm" c="var(--texte-doux)">
                Mot de passe oublié ou compte bloqué ? Contactez l'administrateur de l'application.
              </Text>
            </Stack>
          </form>
        </Box>
      </Center>

      <Box className="panneau-marque" flex={1} visibleFrom="md">
        <Center h="100%" p="xl">
          <Stack gap="xs" align="center" ta="center" maw={420}>
            <Text fz={44} fw={800} lh={1.1}>
              Logistique
            </Text>
            <Text fz={20} fw={500} opacity={0.9}>
              Congo Telecom
            </Text>
            <Text mt="lg" opacity={0.85}>
              Stock, demandes de matériel, achats, parc automobile et équipements, sur les sept sites, depuis le PC, la tablette ou le
              téléphone.
            </Text>
          </Stack>
        </Center>
      </Box>
    </Flex>
  );
}
