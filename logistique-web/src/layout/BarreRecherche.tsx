import { ActionIcon, TextInput, Tooltip } from '@mantine/core';
import { IconCamera, IconSearch } from '@tabler/icons-react';
import { useState } from 'react';
import { useOuvrirCode } from '@/scan/useOuvrirCode';

/** Recherche universelle : on tape ou on scanne (douchette dans le champ, ou bouton appareil photo). */
export function BarreRecherche({ ouvrirCamera, largeur = 300 }: { ouvrirCamera: () => void; largeur?: number | string }) {
  const [texte, setTexte] = useState('');
  const ouvrir = useOuvrirCode();

  const valider = () => {
    const q = texte.trim();
    if (q.length >= 2) {
      void ouvrir(q);
      setTexte('');
    }
  };

  return (
    <TextInput
      w={largeur}
      radius="xl"
      size="md"
      aria-label="Rechercher ou scanner"
      placeholder="Rechercher ou scanner…"
      leftSection={<IconSearch size={18} />}
      rightSection={
        <Tooltip label="Scanner avec l'appareil photo">
          <ActionIcon variant="subtle" radius="xl" onClick={ouvrirCamera} aria-label="Scanner avec l'appareil photo">
            <IconCamera size={18} />
          </ActionIcon>
        </Tooltip>
      }
      value={texte}
      onChange={(e) => setTexte(e.currentTarget.value)}
      onKeyDown={(e) => {
        if (e.key === 'Enter') {
          e.preventDefault();
          valider();
        }
      }}
      styles={{ input: { background: 'var(--fond)', border: 'none', color: 'var(--texte)' } }}
    />
  );
}
