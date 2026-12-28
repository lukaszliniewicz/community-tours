import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';
import { VitePWA } from 'vite-plugin-pwa';

/**
 * Browsers ignore @property inside a shadow root, where most of the app is
 * mounted. Tailwind ships the same defaults as plain declarations for older
 * browsers, so apply those everywhere.
 */
const tailwindDefaultsInShadowRoots = () => ({
  name: 'community-tour-tailwind-shadow-defaults',
  transform(code, id) {
    if (!id.replaceAll('\\', '/').endsWith('/src/style.css')) return null;
    const unconditional = code.replace(
      /(@layer properties\s*\{\s*)@supports[^{]+\{/,
      '$1@media all {',
    );
    if (unconditional === code) this.error('Tailwind no longer emits its property defaults as expected.');
    return { code: unconditional, map: null };
  },
});

export default defineConfig({
  // Asset addresses follow the script that asks for them, wherever the plugin is installed.
  base: './',
  plugins: [
    tailwindcss(),
    tailwindDefaultsInShadowRoots(),
    react(),
    VitePWA({
      strategies: 'injectManifest',
      srcDir: 'src',
      filename: 'sw.js',
      injectRegister: false, // Handled manually by WP
      manifest: false, // Handled dynamically by WP
      devOptions: { enabled: false },
      injectManifest: {
        // Keep the offline shell bounded. Large optional media codecs, the
        // creator, and vector-map engines remain available on demand.
        maximumFileSizeToCacheInBytes: 512 * 1024,
        globIgnores: [
          '**/vendor-maplibre-*.js',
          '**/maplibre-gl-worker-*.js',
          '**/maplibre-geoman*.js',
          '**/heic2any-*.js',
          '**/TourCreatorMode-*.*',
          '**/DocsEditor-*.js',
          '**/DocumentationPage-*.js',
          '**/admin-*.js',
          '**/docs-admin-*.js'
        ]
      }
    })
  ],
  build: {
    outDir: '../wp/community-tour/assets',
    emptyOutDir: true,
    minify: 'esbuild',
    manifest: true,
    license: { fileName: 'licences.md' },
    // Vite 8 raised its default browser baseline. Preserve the Vite 7 floor
    // until product analytics justify intentionally dropping those clients.
    target: ['chrome107', 'edge107', 'firefox104', 'safari16'],
    rolldownOptions: {
      input: {
        index: './src/main.jsx',
        admin: './src/admin.jsx',
        'docs-admin': './src/docs-admin.jsx',
        style: './src/style.css'
      },
      output: {
        entryFileNames: `[name]-[hash].js`,
        chunkFileNames: `[name]-[hash].js`,
        assetFileNames: `[name]-[hash].[ext]`,
        manualChunks(id) {
          // Asset addresses (?url, ?worker) are plain strings and must not pull in their package.
          if (id.includes('?')) return undefined;
          const normalizedId = id.replaceAll('\\', '/');
          if (/\/node_modules\/(react|react-dom|scheduler)\//.test(normalizedId)) {
            return 'vendor-react';
          }
          if (/\/node_modules\/maplibre-gl\//.test(normalizedId)) {
            return 'vendor-maplibre';
          }
          if (/\/node_modules\/@turf\/(distance|helpers)\//.test(normalizedId)) {
            return 'vendor-turf';
          }
        }
      }
    }
  },
  worker: {
    rolldownOptions: {
      output: {
        entryFileNames: `[name]-[hash].js`,
        chunkFileNames: `[name]-[hash].js`,
        assetFileNames: `[name]-[hash].[ext]`
      }
    }
  }
});
