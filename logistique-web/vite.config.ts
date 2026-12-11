import { fileURLToPath, URL } from 'node:url';
import react from '@vitejs/plugin-react';
import { defineConfig, loadEnv } from 'vite';
import { VitePWA } from 'vite-plugin-pwa';

// En développement, Vite renvoie /v1 et /sante vers l'API Laravel (php artisan serve) :
// le navigateur ne parle qu'à une seule adresse, donc pas de réglage CORS à faire côté serveur.
// En production, Nginx fait la même chose (voir LISEZMOI.md).
export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, process.cwd(), '');
  const api = env.VITE_API_CIBLE || 'http://127.0.0.1:8000';
  const proxy = {
    '/v1': { target: api, changeOrigin: true },
    '/sante': { target: api, changeOrigin: true },
  };

  return {
    resolve: { alias: { '@': fileURLToPath(new URL('./src', import.meta.url)) } },
    plugins: [
      react(),
      VitePWA({
        registerType: 'autoUpdate',
        includeAssets: ['favicon.svg', 'apple-touch-icon.png'],
        manifest: {
          name: 'Logistique — Congo Telecom',
          short_name: 'Logistique',
          description: 'Stock, demandes, achats, parc et équipements',
          lang: 'fr',
          start_url: '/',
          display: 'standalone',
          orientation: 'any',
          background_color: '#F4F7FE',
          theme_color: '#422AFB',
          icons: [
            { src: 'icone-192.png', sizes: '192x192', type: 'image/png' },
            { src: 'icone-512.png', sizes: '512x512', type: 'image/png' },
            { src: 'icone-masque-512.png', sizes: '512x512', type: 'image/png', purpose: 'maskable' },
          ],
        },
        workbox: {
          // L'application s'ouvre même sans réseau ; les données (API) ne sont jamais mises en cache.
          navigateFallbackDenylist: [/^\/v1\//, /^\/sante/],
          globPatterns: ['**/*.{js,css,html,svg,png,woff2}'],
        },
      }),
    ],
    server: { host: true, port: 5173, proxy },
    preview: { host: true, port: 4173, proxy },
    build: { chunkSizeWarningLimit: 900 },
  };
});
