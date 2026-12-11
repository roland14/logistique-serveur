import { Combobox, Group, Loader, Text, TextInput, useCombobox } from '@mantine/core';
import { useDebouncedValue } from '@mantine/hooks';
import { IconSearch } from '@tabler/icons-react';
import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { api } from '@/api/client';
import type { Page } from '@/api/types';
import type { ArticleResume } from '@/modules/stock/types';

/**
 * Choix d'un article par recherche (référence, désignation, marque…). Sert dans les saisies et les filtres.
 * Le champ se vide après le choix quand viderApresChoix est vrai (ajout de lignes).
 */
interface Props {
  surChoix: (a: ArticleResume) => void;
  label?: string;
  placeholder?: string;
  viderApresChoix?: boolean;
  autoFocus?: boolean;
  taille?: 'sm' | 'md' | 'lg';
}

export function ChampArticle({ surChoix, label, placeholder = 'Chercher un article…', viderApresChoix = true, autoFocus, taille = 'md' }: Props) {
  const combobox = useCombobox({ onDropdownClose: () => combobox.resetSelectedOption() });
  const [texte, setTexte] = useState('');
  const [terme] = useDebouncedValue(texte.trim(), 250);

  const resultats = useQuery({
    queryKey: ['articles', 'choix', terme],
    queryFn: ({ signal }) => api.get<Page<ArticleResume>>('/v1/catalogue/articles', { recherche: terme, taille: 15 }, signal),
    enabled: terme.length >= 2,
    staleTime: 60_000,
  });
  const options = resultats.data?.elements ?? [];

  const choisir = (id: string) => {
    const a = options.find((o) => o.id === id);
    if (!a) return;
    surChoix(a);
    setTexte(viderApresChoix ? '' : `${a.reference} — ${a.designation}`);
    combobox.closeDropdown();
  };

  return (
    <Combobox store={combobox} onOptionSubmit={choisir} withinPortal>
      <Combobox.Target>
        <TextInput
          label={label}
          size={taille}
          placeholder={placeholder}
          autoFocus={autoFocus}
          leftSection={<IconSearch size={16} />}
          rightSection={resultats.isFetching ? <Loader size={16} /> : null}
          value={texte}
          onChange={(e) => {
            setTexte(e.currentTarget.value);
            combobox.openDropdown();
            combobox.updateSelectedOptionIndex();
          }}
          onFocus={() => combobox.openDropdown()}
          onBlur={() => combobox.closeDropdown()}
        />
      </Combobox.Target>
      <Combobox.Dropdown hidden={terme.length < 2}>
        <Combobox.Options mah={320} style={{ overflowY: 'auto' }}>
          {options.length === 0 ? (
            <Combobox.Empty>{resultats.isFetching ? 'Recherche…' : 'Aucun article trouvé'}</Combobox.Empty>
          ) : (
            options.map((a) => (
              <Combobox.Option value={a.id} key={a.id}>
                <Group gap="xs" wrap="nowrap">
                  <Text size="sm" fw={700} miw={110}>
                    {a.reference}
                  </Text>
                  <Text size="sm" c="dimmed" lineClamp={1}>
                    {a.designation}
                  </Text>
                </Group>
              </Combobox.Option>
            ))
          )}
        </Combobox.Options>
      </Combobox.Dropdown>
    </Combobox>
  );
}
