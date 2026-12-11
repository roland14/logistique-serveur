import { Badge, Select, Text } from '@mantine/core';
import { IconMapPin } from '@tabler/icons-react';
import { useSite } from '@/auth/SiteProvider';

const TOUS = '__tous__';

/** Site de travail. Un seul site : simple étiquette. Plusieurs : liste, avec « Tous mes sites ». */
export function ChoixSite({ largeur = 190 }: { largeur?: number | string }) {
  const { sites, siteId, choisir } = useSite();

  if (sites.length === 0) return null;
  if (sites.length === 1) {
    return (
      <Badge size="lg" variant="light" leftSection={<IconMapPin size={14} />} radius="xl">
        {sites[0].code}
      </Badge>
    );
  }

  return (
    <Select
      w={largeur}
      radius="xl"
      size="md"
      aria-label="Site de travail"
      leftSection={<IconMapPin size={16} />}
      allowDeselect={false}
      comboboxProps={{ withinPortal: true, width: 280, position: 'bottom-end' }}
      renderOption={({ option }) => {
        const s = sites.find((x) => x.id === option.value);
        return (
          <div>
            <Text size="sm" fw={600}>
              {option.label}
            </Text>
            {s && (
              <Text size="xs" c="dimmed">
                {s.nom}
              </Text>
            )}
          </div>
        );
      }}
      data={[{ value: TOUS, label: 'Tous mes sites' }, ...sites.map((s) => ({ value: s.id, label: s.code }))]}
      value={siteId ?? TOUS}
      onChange={(v) => choisir(!v || v === TOUS ? null : v)}
      styles={{ input: { background: 'var(--fond)', border: 'none', color: 'var(--texte)', fontWeight: 600 } }}
    />
  );
}
