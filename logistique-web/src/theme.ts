import { createTheme, type MantineColorsTuple } from '@mantine/core';

/**
 * Thème inspiré de Horizon UI : violet de marque, fond gris-bleu très clair, cartes blanches très arrondies,
 * ombres douces, police DM Sans, textes bleu marine.
 */
const marque: MantineColorsTuple = [
  '#efebff',
  '#dcd3ff',
  '#b6a5ff',
  '#8e74ff',
  '#7551ff',
  '#5d3bfd',
  '#4b2ffc',
  '#422afb', // couleur principale
  '#3311db',
  '#2111a5',
];

const marine: MantineColorsTuple = [
  '#e9edf7',
  '#c9d1e8',
  '#a3aed0', // gris secondaire Horizon
  '#8f9bba',
  '#707eae',
  '#4a5a8c',
  '#2b3674', // texte principal
  '#1b254b',
  '#111c44', // cartes en mode sombre
  '#0b1437', // fond en mode sombre
];

export const theme = createTheme({
  primaryColor: 'marque',
  primaryShade: { light: 7, dark: 4 },
  colors: { marque, marine },
  fontFamily: "'DM Sans', system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif",
  headings: { fontFamily: "'DM Sans', system-ui, sans-serif", fontWeight: '700' },
  defaultRadius: 'md',
  radius: { xs: '6px', sm: '10px', md: '14px', lg: '16px', xl: '20px' },
  shadows: {
    xs: '0 2px 6px rgba(112, 144, 176, 0.08)',
    sm: '14px 17px 40px 4px rgba(112, 144, 176, 0.08)',
    md: '14px 17px 40px 4px rgba(112, 144, 176, 0.12)',
  },
  cursorType: 'pointer',
  components: {
    Card: { defaultProps: { radius: 'xl', padding: 'lg', shadow: 'sm' } },
    Paper: { defaultProps: { radius: 'xl' } },
    Button: { defaultProps: { radius: 'md' } },
    TextInput: { defaultProps: { radius: 'md' } },
    PasswordInput: { defaultProps: { radius: 'md' } },
    Select: { defaultProps: { radius: 'md' } },
    Badge: { defaultProps: { radius: 'sm' } },
  },
});
