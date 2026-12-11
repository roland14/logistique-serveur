import { Badge, Box, Button, Card, Group, Text, Timeline, Title, type ButtonProps } from '@mantine/core';
import { notifications } from '@mantine/notifications';
import { IconPrinter } from '@tabler/icons-react';
import { useState, type ReactNode } from 'react';
import { messageErreur, ouvrirDocument, type Options } from '@/api/client';
import { dateHeure } from '@/dates';

/** Carte avec un titre et des actions à droite, pour les tableaux et les blocs de détail. */
export function Bloc({ titre, actions, children, p = 'lg' }: { titre?: ReactNode; actions?: ReactNode; children: ReactNode; p?: string | number }) {
  return (
    <Card p={p}>
      {(titre || actions) && (
        <Group justify="space-between" mb="md" gap="sm">
          {typeof titre === 'string' ? (
            <Title order={4} c="var(--texte)">
              {titre}
            </Title>
          ) : (
            titre
          )}
          {actions}
        </Group>
      )}
      {children}
    </Card>
  );
}

/** Étiquette de statut, avec une couleur par statut. */
const COULEURS: Record<string, string> = {
  VALIDE: 'teal',
  ANNULE: 'gray',
  EN_TRANSIT: 'blue',
  RECU: 'teal',
  RECU_AVEC_ECART: 'orange',
  EN_STOCK: 'teal',
  SORTI: 'gray',
  REBUT: 'red',
  PERDU: 'red',
  HORS_STOCK: 'gray',
};

export function BadgeStatut({ statut, libelle }: { statut: string; libelle?: string }) {
  return (
    <Badge color={COULEURS[statut] ?? 'marque'} variant="light" tt="none">
      {libelle ?? statut.charAt(0) + statut.slice(1).toLowerCase().replace(/_/g, ' ')}
    </Badge>
  );
}

/** Bouton qui ouvre un PDF de l'API (bon, étiquettes…) dans un nouvel onglet. */
export function BoutonDocument({
  chemin,
  params,
  children = 'Imprimer',
  ...props
}: { chemin: string; params?: Options['params']; children?: ReactNode } & ButtonProps) {
  const [envoi, setEnvoi] = useState(false);
  return (
    <Button
      leftSection={<IconPrinter size={18} />}
      variant="light"
      loading={envoi}
      {...props}
      onClick={async () => {
        setEnvoi(true);
        try {
          await ouvrirDocument(chemin, params);
        } catch (e) {
          notifications.show({ color: 'red', title: 'Document impossible', message: messageErreur(e) });
        } finally {
          setEnvoi(false);
        }
      }}
    >
      {children}
    </Button>
  );
}

/** Piste d'audit : qui a fait quoi, quand. */
const ACTIONS: Record<string, string> = {
  CREATION: 'Création',
  SAISIE: 'Saisie',
  ANNULATION: 'Annulation',
  IMPRESSION: 'Impression',
  EXPEDITION: 'Expédition',
  RECEPTION: 'Réception',
};

export function Historique({ lignes }: { lignes: Array<{ horodatage: string; action: string; par: string | null }> }) {
  if (lignes.length === 0) return <Text size="sm" c="dimmed">Aucun événement.</Text>;
  return (
    <Timeline bulletSize={14} lineWidth={2} active={lignes.length}>
      {lignes.map((h, i) => (
        <Timeline.Item key={i} title={ACTIONS[h.action] ?? h.action.charAt(0) + h.action.slice(1).toLowerCase().replace(/_/g, ' ')}>
          <Text size="xs" c="dimmed">
            {dateHeure(h.horodatage)}
            {h.par ? ` · ${h.par}` : ''}
          </Text>
        </Timeline.Item>
      ))}
    </Timeline>
  );
}

/** Ligne « libellé : valeur » des fiches. */
export function Info({ libelle, children }: { libelle: string; children: ReactNode }) {
  return (
    <Box>
      <Text size="xs" c="var(--texte-doux)" fw={500}>
        {libelle}
      </Text>
      <Text size="sm" fw={600} c="var(--texte)" component="div">
        {children || '—'}
      </Text>
    </Box>
  );
}
