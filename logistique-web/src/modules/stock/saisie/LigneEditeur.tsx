import { ActionIcon, Anchor, Badge, Box, Grid, Group, NumberInput, Paper, Select, TagsInput, Text, TextInput } from '@mantine/core';
import { IconTrash } from '@tabler/icons-react';
import { Link } from 'react-router';
import { qte } from '@/format';
import { useConditionnements, useDisponible } from '../requetes';
import type { Emplacement } from '../types';
import { controler, quantiteSaisie, type LigneSaisie, type ModeSaisie } from './lignes';

interface Props {
  ligne: LigneSaisie;
  numero: number;
  mode: ModeSaisie;
  siteId: string | null;
  emplacements: Emplacement[];
  active: boolean;
  modifier: (l: LigneSaisie) => void;
  retirer: () => void;
  activer: () => void;
  afficherErreur: boolean;
}

/** Une ligne de saisie : quantité (ou nombre de cartons), emplacement, lot, numéros de série, prix. */
export function LigneEditeur({ ligne: l, numero, mode, siteId, emplacements, active, modifier, retirer, activer, afficherErreur }: Props) {
  const conditionnements = useConditionnements(l.article.mode_suivi === 'SERIE' ? null : l.article.id);
  const disponible = useDisponible(mode !== 'entree' ? l.article.id : null, siteId);
  const dispo = disponible.data?.sites.find((s) => s.site_id === siteId);
  const k = conditionnements.data?.find((c) => c.id === l.conditionnementId);
  const enBase = k ? (Number(l.nombre) || 0) * k.quantite : quantiteSaisie(l);
  const depasse = mode !== 'entree' && dispo !== undefined && enBase > dispo.disponible;
  const erreur = afficherErreur ? controler(l, mode) : null;
  const serie = l.article.mode_suivi === 'SERIE';
  const lot = l.article.mode_suivi === 'LOT';

  const unites = [
    { value: '', label: l.article.unite },
    ...(conditionnements.data ?? []).map((c) => ({ value: c.id, label: `${c.code} (${qte(c.quantite)} ${l.article.unite})` })),
  ];

  return (
    <Paper
      p="md"
      radius="lg"
      onClick={activer}
      onFocusCapture={activer}
      style={{
        background: 'var(--fond)',
        outline: active ? '2px solid var(--mantine-color-marque-5)' : erreur || depasse ? '2px solid var(--mantine-color-red-5)' : 'none',
      }}
    >
      <Group justify="space-between" wrap="nowrap" mb="sm" align="flex-start">
        <Box miw={0}>
          <Group gap={6}>
            <Badge size="sm" variant="filled" circle>
              {numero}
            </Badge>
            <Anchor component={Link} to={`/articles/${l.article.id}`} target="_blank" fw={700} c="var(--texte)">
              {l.article.reference}
            </Anchor>
            {serie && (
              <Badge size="xs" color="grape" variant="light" tt="none">
                N° de série
              </Badge>
            )}
            {lot && (
              <Badge size="xs" color="grape" variant="light" tt="none">
                Par lot
              </Badge>
            )}
          </Group>
          <Text size="sm" c="dimmed" lineClamp={1}>
            {l.article.designation}
          </Text>
        </Box>
        <ActionIcon variant="subtle" color="red" onClick={retirer} aria-label="Retirer la ligne">
          <IconTrash size={18} />
        </ActionIcon>
      </Group>

      <Grid gap="sm">
        {serie ? (
          <Grid.Col span={12}>
            <TagsInput
              label={`Numéros de série (${l.series.length})`}
              description="Scannez chaque appareil, ou tapez le numéro puis Entrée"
              placeholder="N° de série…"
              value={l.series}
              onChange={(v) => modifier({ ...l, series: Array.from(new Set(v.map((x) => x.trim().toUpperCase()).filter(Boolean))) })}
              splitChars={[',', ' ', ';']}
              clearable
            />
          </Grid.Col>
        ) : (
          <>
            <Grid.Col span={{ base: 6, sm: 3 }}>
              <NumberInput
                label={k ? `Nombre de ${k.code.toLowerCase()}` : 'Quantité'}
                min={0}
                decimalScale={k ? 3 : l.article.decimales}
                decimalSeparator=","
                thousandSeparator=" "
                value={k ? l.nombre : l.quantite}
                onChange={(v) => modifier(k ? { ...l, nombre: v === '' ? '' : Number(v) } : { ...l, quantite: v === '' ? '' : Number(v) })}
                error={depasse ? `Disponible : ${qte(dispo?.disponible)}` : undefined}
              />
            </Grid.Col>
            <Grid.Col span={{ base: 6, sm: 3 }}>
              <Select
                label="Unité"
                data={unites}
                value={l.conditionnementId ?? ''}
                allowDeselect={false}
                onChange={(v) => {
                  const q = quantiteSaisie(l);
                  modifier(v ? { ...l, conditionnementId: v, nombre: q || 1, quantite: '' } : { ...l, conditionnementId: null, quantite: q || 1, nombre: '' });
                }}
              />
            </Grid.Col>
          </>
        )}

        {emplacements.length > 0 && (
          <Grid.Col span={{ base: 12, sm: serie ? 6 : 3 }}>
            <Select
              label={mode === 'entree' ? 'Ranger dans' : 'Prendre dans'}
              placeholder={mode === 'entree' ? 'Emplacement général' : 'Automatique'}
              data={emplacements
                .filter((e) => (mode === 'entree' ? e.type_emplacement !== 'EXPEDITION' : true))
                .map((e) => ({ value: e.id, label: e.type_emplacement === 'QUARANTAINE' ? `${e.code} (quarantaine)` : e.code }))}
              value={l.emplacementId}
              onChange={(v) => modifier({ ...l, emplacementId: v })}
              clearable
              searchable
            />
          </Grid.Col>
        )}

        {lot && (
          <>
            <Grid.Col span={{ base: 6, sm: 3 }}>
              <TextInput
                label={mode === 'entree' ? 'N° de lot' : 'Lot (facultatif)'}
                placeholder={mode === 'entree' ? '' : 'Le plus ancien'}
                value={l.lot}
                onChange={(e) => modifier({ ...l, lot: e.currentTarget.value })}
              />
            </Grid.Col>
            {mode === 'entree' && (
              <Grid.Col span={{ base: 6, sm: 3 }}>
                <TextInput type="date" label="Péremption" value={l.datePeremption} onChange={(e) => modifier({ ...l, datePeremption: e.currentTarget.value })} />
              </Grid.Col>
            )}
          </>
        )}

        {mode === 'entree' && (
          <Grid.Col span={{ base: 6, sm: 3 }}>
            <NumberInput
              label="Prix unitaire (F)"
              description={k ? `par ${l.article.unite}` : undefined}
              min={0}
              decimalScale={4}
              decimalSeparator=","
              thousandSeparator=" "
              value={l.prixUnitaire}
              onChange={(v) => modifier({ ...l, prixUnitaire: v === '' ? '' : Number(v) })}
            />
          </Grid.Col>
        )}
      </Grid>

      <Group justify="space-between" mt={6} gap="xs">
        <Text size="xs" c={erreur ? 'red' : 'dimmed'}>
          {erreur ?? (k ? `= ${qte(enBase, l.article.unite)}` : '')}
        </Text>
        {mode !== 'entree' && dispo !== undefined && (
          <Text size="xs" c={depasse ? 'red' : 'dimmed'}>
            Disponible sur le site : {qte(dispo.disponible, l.article.unite)}
            {dispo.disponible_en_conditionnements ? ` (${dispo.disponible_en_conditionnements})` : ''}
          </Text>
        )}
        {mode !== 'entree' && disponible.data && dispo === undefined && (
          <Text size="xs" c="red">
            Aucun stock de cet article sur ce site.
          </Text>
        )}
      </Group>
    </Paper>
  );
}
