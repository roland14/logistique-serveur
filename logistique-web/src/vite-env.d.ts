/// <reference types="vite/client" />

interface ImportMetaEnv {
  readonly VITE_API_CIBLE?: string;
  readonly VITE_INACTIVITE_MINUTES?: string;
}

interface ImportMeta {
  readonly env: ImportMetaEnv;
}
