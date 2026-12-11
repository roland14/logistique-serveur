import { Avatar, Menu, Text, UnstyledButton, useMantineColorScheme } from '@mantine/core';
import { IconKey, IconLogout, IconMoon, IconSun, IconUser } from '@tabler/icons-react';
import { useNavigate } from 'react-router';
import { useAuth, useMoi } from '@/auth/AuthProvider';
import { initiales } from '@/auth/droits';

export function MenuUtilisateur() {
  const moi = useMoi();
  const { deconnecter } = useAuth();
  const naviguer = useNavigate();
  const { colorScheme, toggleColorScheme } = useMantineColorScheme();
  const u = moi.utilisateur;

  return (
    <Menu position="bottom-end" width={240} shadow="md" radius="lg" withinPortal>
      <Menu.Target>
        <UnstyledButton aria-label="Mon compte">
          <Avatar color="marque" variant="filled" radius="xl">
            {initiales(u.nom_complet)}
          </Avatar>
        </UnstyledButton>
      </Menu.Target>
      <Menu.Dropdown>
        <Menu.Label>
          <Text size="sm" fw={700} c="var(--texte)">
            {u.nom_complet}
          </Text>
          <Text size="xs" c="dimmed">
            {u.fonction ?? u.identifiant}
          </Text>
        </Menu.Label>
        <Menu.Divider />
        <Menu.Item leftSection={<IconUser size={16} />} onClick={() => naviguer('/profil')}>
          Mon profil
        </Menu.Item>
        <Menu.Item leftSection={<IconKey size={16} />} onClick={() => naviguer('/mot-de-passe')}>
          Changer mon mot de passe
        </Menu.Item>
        <Menu.Item leftSection={colorScheme === 'dark' ? <IconSun size={16} /> : <IconMoon size={16} />} onClick={toggleColorScheme}>
          {colorScheme === 'dark' ? 'Mode clair' : 'Mode sombre'}
        </Menu.Item>
        <Menu.Divider />
        <Menu.Item color="red" leftSection={<IconLogout size={16} />} onClick={() => void deconnecter()}>
          Se déconnecter
        </Menu.Item>
      </Menu.Dropdown>
    </Menu>
  );
}
