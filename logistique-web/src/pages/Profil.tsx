import { Badge, Box, Button, Card, Grid, Group, Modal, Stack, Table, Text, Title } from '@mantine/core';
import { notifications } from '@mantine/notifications';
import { IconDevices, IconKey } from '@tabler/icons-react';
import { useState } from 'react';
import { useNavigate } from 'react-router';
import { messageErreur } from '@/api/client';
import { useAuth, useMoi } from '@/auth/AuthProvider';
import { EnTetePage } from '@/components/communs';
import { date, dateHeure } from '@/dates';

export function Profil() {
  const moi = useMoi();
  const { deconnecterPartout } = useAuth();
  const naviguer = useNavigate();
  const [confirmer, setConfirmer] = useState(false);
  const [envoi, setEnvoi] = useState(false);
  const u = moi.utilisateur;

  const partout = async () => {
    setEnvoi(true);
    try {
      await deconnecterPartout();
    } catch (e) {
      notifications.show({ color: 'red', title: 'Échec', message: messageErreur(e) });
      setEnvoi(false);
    }
  };

  const ligne = (libelle: string, valeur: string | null) => (
    <Group justify="space-between" py={6} style={{ borderBottom: '1px solid var(--bordure)' }}>
      <Text size="sm" c="var(--texte-doux)">
        {libelle}
      </Text>
      <Text size="sm" fw={600} c="var(--texte)">
        {valeur || '—'}
      </Text>
    </Group>
  );

  return (
    <Box>
      <EnTetePage titre="Mon profil" fil={[{ libelle: 'Accueil', lien: '/' }]} />
      <Grid gap="lg">
        <Grid.Col span={{ base: 12, md: 5 }}>
          <Card>
            <Title order={4} c="var(--texte)" mb="sm">
              {u.nom_complet}
            </Title>
            {ligne('Identifiant', u.identifiant)}
            {ligne('E-mail', u.email)}
            {ligne('Téléphone', u.telephone)}
            {ligne('Fonction', u.fonction)}
            {ligne('Dernière connexion', dateHeure(u.derniere_connexion))}
            <Stack mt="lg" gap="sm">
              <Button leftSection={<IconKey size={18} />} variant="light" onClick={() => naviguer('/mot-de-passe')}>
                Changer mon mot de passe
              </Button>
              <Button leftSection={<IconDevices size={18} />} variant="subtle" color="red" onClick={() => setConfirmer(true)}>
                Me déconnecter de tous mes appareils
              </Button>
            </Stack>
          </Card>
        </Grid.Col>
        <Grid.Col span={{ base: 12, md: 7 }}>
          <Card>
            <Title order={4} c="var(--texte)" mb="sm">
              Mes rôles
            </Title>
            {moi.affectations.length === 0 ? (
              <Text c="dimmed" size="sm">
                Aucun rôle en cours. Demandez à l'administrateur de vous en attribuer un.
              </Text>
            ) : (
              <Table.ScrollContainer minWidth={420}>
                <Table verticalSpacing="sm">
                  <Table.Thead>
                    <Table.Tr>
                      <Table.Th>Rôle</Table.Th>
                      <Table.Th>Sites</Table.Th>
                      <Table.Th>Période</Table.Th>
                    </Table.Tr>
                  </Table.Thead>
                  <Table.Tbody>
                    {moi.affectations.map((a) => (
                      <Table.Tr key={a.id}>
                        <Table.Td>
                          <Text fw={600} size="sm" c="var(--texte)">
                            {a.role_nom}
                          </Text>
                          {a.motif && (
                            <Text size="xs" c="dimmed">
                              {a.motif}
                            </Text>
                          )}
                        </Table.Td>
                        <Table.Td>
                          {a.tous_sites ? (
                            <Badge variant="light">Tous les sites</Badge>
                          ) : (
                            <Group gap={4}>
                              {a.sites.map((s) => (
                                <Badge key={s.id} variant="light" color="gray">
                                  {s.code}
                                </Badge>
                              ))}
                            </Group>
                          )}
                        </Table.Td>
                        <Table.Td>
                          <Text size="sm">
                            depuis le {date(a.date_debut)}
                            {a.date_fin ? ` jusqu'au ${date(a.date_fin)}` : ''}
                          </Text>
                        </Table.Td>
                      </Table.Tr>
                    ))}
                  </Table.Tbody>
                </Table>
              </Table.ScrollContainer>
            )}
          </Card>
        </Grid.Col>
      </Grid>

      <Modal opened={confirmer} onClose={() => setConfirmer(false)} title="Déconnecter tous les appareils ?" centered radius="xl">
        <Text size="sm" mb="lg">
          Toutes vos sessions seront fermées, y compris celle-ci. À utiliser si vous avez perdu un téléphone ou oublié de vous déconnecter
          sur un poste partagé.
        </Text>
        <Group justify="flex-end">
          <Button variant="subtle" color="gray" onClick={() => setConfirmer(false)}>
            Annuler
          </Button>
          <Button color="red" loading={envoi} onClick={() => void partout()}>
            Tout déconnecter
          </Button>
        </Group>
      </Modal>
    </Box>
  );
}
