import { ActionIcon, Alert, Badge, Box, Button, Group, Modal, NumberInput, Stack, Switch, Table, Text } from '@mantine/core';
import { notifications } from '@mantine/notifications';
import { IconInfoCircle, IconPencil, IconPlus, IconTrash } from '@tabler/icons-react';
import { useState } from 'react';
import { useSearchParams } from 'react-router';
import { api, messageErreur } from '@/api/client';
import { useMoi } from '@/auth/AuthProvider';
import { peut } from '@/auth/droits';
import { useSite } from '@/auth/SiteProvider';
import { ChampArticle } from '@/components/ChampArticle';
import { Chargement, EnTetePage, ErreurChargement, EtatVide } from '@/components/communs';
import { Bloc } from '@/components/elements';
import { qte } from '@/format';
import { useRafraichirStock, useSeuils } from '../requetes';

interface Edition {
  articleId: string;
  libelle: string;
  minimum: number | '';
  maximum: number | '';
}

/** Seuils mini / maxi par site, et ce qu'il faut commander (stock libre + en route + en commande ≤ minimum). */
export function Seuils() {
  const moi = useMoi();
  const { siteId, site } = useSite();
  const [params] = useSearchParams();
  const [aCommander, setACommander] = useState(params.get('a_commander') === '1');
  const seuils = useSeuils(siteId, aCommander);
  const rafraichir = useRafraichirStock();
  const [edition, setEdition] = useState<Edition | null>(null);
  const [envoi, setEnvoi] = useState(false);
  const gerer = peut(moi, 'stock.seuils.gerer', siteId);

  const enregistrer = async () => {
    if (!edition || !siteId) return;
    setEnvoi(true);
    try {
      await fetchPut(siteId, edition);
      rafraichir();
      setEdition(null);
      notifications.show({ color: 'green', message: 'Seuils enregistrés.' });
    } catch (e) {
      notifications.show({ color: 'red', title: 'Enregistrement impossible', message: messageErreur(e) });
    } finally {
      setEnvoi(false);
    }
  };

  const supprimer = async (articleId: string) => {
    if (!siteId) return;
    try {
      await api.delete(`/v1/stock/seuils?site_id=${siteId}&article_id=${articleId}`);
      rafraichir();
    } catch (e) {
      notifications.show({ color: 'red', message: messageErreur(e) });
    }
  };

  return (
    <Box>
      <EnTetePage
        titre="Seuils et réapprovisionnement"
        fil={[{ libelle: 'Stock', lien: '/stock' }]}
        actions={
          gerer &&
          siteId && (
            <Button leftSection={<IconPlus size={18} />} onClick={() => setEdition({ articleId: '', libelle: '', minimum: '', maximum: '' })}>
              Ajouter un seuil
            </Button>
          )
        }
      />
      {!siteId ? (
        <EtatVide titre="Choisissez un site" texte="Les seuils se règlent site par site : choisissez le site en haut de l'écran." />
      ) : (
        <Bloc
          titre={`Articles suivis à ${site?.code ?? ''}`}
          actions={<Switch label="Seulement à commander" checked={aCommander} onChange={(e) => setACommander(e.currentTarget.checked)} />}
        >
          <Alert color="blue" variant="light" icon={<IconInfoCircle />} radius="lg" mb="md">
            <Text size="sm">
              « Projeté » = stock libre + en route vers le site + en commande. Quand il descend au minimum, la quantité suggérée remonte au maximum.
            </Text>
          </Alert>
          {seuils.isError ? (
            <ErreurChargement erreur={seuils.error} />
          ) : seuils.isLoading ? (
            <Chargement />
          ) : !seuils.data?.length ? (
            <EtatVide titre={aCommander ? 'Rien à commander' : 'Aucun seuil défini'} />
          ) : (
            <Table.ScrollContainer minWidth={820}>
              <Table verticalSpacing="sm" highlightOnHover>
                <Table.Thead>
                  <Table.Tr>
                    <Table.Th>Article</Table.Th>
                    <Table.Th ta="right">Mini</Table.Th>
                    <Table.Th ta="right">Maxi</Table.Th>
                    <Table.Th ta="right">Libre</Table.Th>
                    <Table.Th ta="right">En route</Table.Th>
                    <Table.Th ta="right">En commande</Table.Th>
                    <Table.Th ta="right">Projeté</Table.Th>
                    <Table.Th ta="right">À commander</Table.Th>
                    {gerer && <Table.Th />}
                  </Table.Tr>
                </Table.Thead>
                <Table.Tbody>
                  {seuils.data.map((s) => (
                    <Table.Tr key={s.article_id}>
                      <Table.Td>
                        <Text fw={700} size="sm">
                          {s.reference}
                        </Text>
                        <Text size="xs" c="dimmed" lineClamp={1}>
                          {s.designation}
                        </Text>
                      </Table.Td>
                      <Table.Td ta="right">{qte(s.minimum)}</Table.Td>
                      <Table.Td ta="right">{qte(s.maximum)}</Table.Td>
                      <Table.Td ta="right">
                        {s.rupture ? (
                          <Badge color="red" tt="none">
                            Rupture
                          </Badge>
                        ) : (
                          qte(s.libre)
                        )}
                      </Table.Td>
                      <Table.Td ta="right">{s.en_transit ? qte(s.en_transit) : '—'}</Table.Td>
                      <Table.Td ta="right">{s.en_commande ? qte(s.en_commande) : '—'}</Table.Td>
                      <Table.Td ta="right" fw={600}>
                        {qte(s.projete)}
                      </Table.Td>
                      <Table.Td ta="right">
                        {s.a_commander ? (
                          <Text fw={700} c="orange" size="sm">
                            {qte(s.quantite_suggeree, s.unite)}
                          </Text>
                        ) : (
                          '—'
                        )}
                      </Table.Td>
                      {gerer && (
                        <Table.Td>
                          <Group gap={4} wrap="nowrap" justify="flex-end">
                            <ActionIcon
                              variant="subtle"
                              aria-label="Modifier"
                              onClick={() => setEdition({ articleId: s.article_id, libelle: `${s.reference} — ${s.designation}`, minimum: s.minimum, maximum: s.maximum })}
                            >
                              <IconPencil size={16} />
                            </ActionIcon>
                            <ActionIcon variant="subtle" color="red" aria-label="Supprimer" onClick={() => void supprimer(s.article_id)}>
                              <IconTrash size={16} />
                            </ActionIcon>
                          </Group>
                        </Table.Td>
                      )}
                    </Table.Tr>
                  ))}
                </Table.Tbody>
              </Table>
            </Table.ScrollContainer>
          )}
        </Bloc>
      )}

      <Modal opened={edition !== null} onClose={() => setEdition(null)} title="Seuils de l'article" centered radius="xl">
        {edition && (
          <Stack>
            {edition.libelle ? (
              <Text fw={600}>{edition.libelle}</Text>
            ) : (
              <ChampArticle viderApresChoix={false} label="Article" surChoix={(a) => setEdition({ ...edition, articleId: a.id, libelle: `${a.reference} — ${a.designation}` })} />
            )}
            <Group grow>
              <NumberInput label="Minimum" min={0} decimalSeparator="," value={edition.minimum} onChange={(v) => setEdition({ ...edition, minimum: v === '' ? '' : Number(v) })} />
              <NumberInput label="Maximum" min={0} decimalSeparator="," value={edition.maximum} onChange={(v) => setEdition({ ...edition, maximum: v === '' ? '' : Number(v) })} />
            </Group>
            <Group justify="flex-end">
              <Button variant="subtle" color="gray" onClick={() => setEdition(null)}>
                Annuler
              </Button>
              <Button
                loading={envoi}
                disabled={!edition.articleId || edition.minimum === '' || edition.maximum === '' || Number(edition.maximum) <= 0}
                onClick={() => void enregistrer()}
              >
                Enregistrer
              </Button>
            </Group>
          </Stack>
        )}
      </Modal>
    </Box>
  );
}

function fetchPut(siteId: string, e: Edition) {
  return api.put('/v1/stock/seuils', { site_id: siteId, article_id: e.articleId, minimum: Number(e.minimum), maximum: Number(e.maximum) });
}
