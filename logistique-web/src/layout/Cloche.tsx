import { ActionIcon, Anchor, Box, Divider, Group, Indicator, Popover, ScrollArea, Stack, Text, UnstyledButton } from '@mantine/core';
import { IconBell } from '@tabler/icons-react';
import { useState } from 'react';
import { Link, useNavigate } from 'react-router';
import { useCompteurNotifications, useMarquerLue, useNotifications, useToutLire } from '@/api/requetes';
import type { Notification } from '@/api/types';
import { lienEntite } from '@/config/menu';
import { depuis } from '@/dates';

const COULEUR: Record<Notification['niveau'], string> = { INFO: 'blue', ALERTE: 'orange', URGENT: 'red' };

/** Cloche : pastille du nombre de non lues (rouge s'il y a de l'urgent), et les dernières non lues. */
export function Cloche() {
  const [ouvert, setOuvert] = useState(false);
  const compteur = useCompteurNotifications();
  const nonLues = compteur.data?.non_lues ?? 0;
  const urgentes = compteur.data?.urgentes ?? 0;

  return (
    <Popover opened={ouvert} onChange={setOuvert} width={360} position="bottom-end" shadow="md" radius="lg" withinPortal>
      <Popover.Target>
        <Indicator
          disabled={nonLues === 0}
          label={nonLues > 99 ? '99+' : nonLues}
          size={18}
          color={urgentes > 0 ? 'red' : 'marque'}
          offset={6}
        >
          <ActionIcon variant="subtle" color="gray" size="lg" radius="xl" onClick={() => setOuvert((o) => !o)} aria-label="Notifications">
            <IconBell size={22} color="var(--texte-doux)" />
          </ActionIcon>
        </Indicator>
      </Popover.Target>
      <Popover.Dropdown p={0}>{ouvert && <ListeCourte fermer={() => setOuvert(false)} />}</Popover.Dropdown>
    </Popover>
  );
}

function ListeCourte({ fermer }: { fermer: () => void }) {
  const liste = useNotifications(1, true, 8);
  const lue = useMarquerLue();
  const toutLire = useToutLire();
  const naviguer = useNavigate();
  const elements = liste.data?.elements ?? [];

  const ouvrir = (n: Notification) => {
    lue.mutate(n.id);
    const lien = lienEntite(n.entite, n.entite_id);
    fermer();
    if (lien) naviguer(lien);
  };

  return (
    <Box>
      <Group justify="space-between" px="md" py="sm">
        <Text fw={700} c="var(--texte)">
          Notifications
        </Text>
        {elements.length > 0 && (
          <Anchor size="sm" component="button" onClick={() => toutLire.mutate()}>
            Tout marquer comme lu
          </Anchor>
        )}
      </Group>
      <Divider color="var(--bordure)" />
      <ScrollArea.Autosize mah={380}>
        {liste.isLoading ? (
          <Text c="dimmed" size="sm" p="md">
            Chargement…
          </Text>
        ) : elements.length === 0 ? (
          <Text c="dimmed" size="sm" p="md" ta="center">
            Aucune notification non lue.
          </Text>
        ) : (
          <Stack gap={0}>
            {elements.map((n) => (
              <UnstyledButton key={n.id} onClick={() => ouvrir(n)} px="md" py="sm" style={{ borderBottom: '1px solid var(--bordure)' }}>
                <Group gap="sm" wrap="nowrap" align="flex-start">
                  <Box w={8} h={8} mt={7} style={{ borderRadius: 4, flexShrink: 0, background: `var(--mantine-color-${COULEUR[n.niveau]}-6)` }} />
                  <Box miw={0}>
                    <Text size="sm" fw={600} c="var(--texte)" lineClamp={2}>
                      {n.titre}
                    </Text>
                    {n.message && (
                      <Text size="xs" c="dimmed" lineClamp={2}>
                        {n.message}
                      </Text>
                    )}
                    <Text size="xs" c="var(--texte-doux)" mt={2}>
                      {depuis(n.cree_le)}
                      {n.site ? ` · ${n.site}` : ''}
                    </Text>
                  </Box>
                </Group>
              </UnstyledButton>
            ))}
          </Stack>
        )}
      </ScrollArea.Autosize>
      <Divider color="var(--bordure)" />
      <Anchor component={Link} to="/notifications" onClick={fermer} display="block" ta="center" py="sm" size="sm" fw={600}>
        Toutes les notifications
      </Anchor>
    </Box>
  );
}
