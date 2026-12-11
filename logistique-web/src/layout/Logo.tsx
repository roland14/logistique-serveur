import { Group, Text } from '@mantine/core';

/** Nom de l'application à la manière du logo texte d'Horizon : un mot gras, un mot léger. */
export function Logo({ taille = 24 }: { taille?: number }) {
  return (
    <Group gap={6} wrap="nowrap">
      <Text fz={taille} fw={800} c="var(--texte)" lh={1} style={{ letterSpacing: '-0.02em' }}>
        LOGISTIQUE
      </Text>
      <Text fz={taille * 0.55} fw={400} c="var(--texte-doux)" lh={1} tt="uppercase">
        CT
      </Text>
    </Group>
  );
}
