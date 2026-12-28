import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

import {
  buildNavigationSearch,
  hasControlledNavigationTarget,
  parseNavigationSearch,
} from '../src/utils/navigationState.js';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const repositoryRoot = path.resolve(frontendRoot, '..');
const readFrontend = (relativePath) => fs.readFileSync(path.join(frontendRoot, relativePath), 'utf8');
const readPlugin = (relativePath) => fs.readFileSync(
  path.join(repositoryRoot, 'wp', 'community-tour', relativePath),
  'utf8',
);

test('navigation query codec preserves host and access parameters', () => {
  const search = buildNavigationSearch(
    '?page_id=42&token=secret&profile_token=profile&story=7&media=2#ignored',
    {
      fullscreenStopId: 11,
    },
  );
  const params = new URLSearchParams(search);

  assert.equal(params.get('page_id'), '42');
  assert.equal(params.get('token'), 'secret');
  assert.equal(params.get('profile_token'), 'profile');
  assert.equal(params.get('stop'), '11');
  assert.equal(params.has('story'), false);
  assert.equal(params.has('media'), false);
  assert.equal(hasControlledNavigationTarget(search), true);
});

test('navigation query codec applies a single deterministic view target', () => {
  const storySearch = buildNavigationSearch('', {
    showBatchWizard: false,
    fullscreenTour: true,
    tourFullscreenTab: 'stories',
    activeGlobalStoryId: 9,
    fullscreenStopId: 2,
  });
  assert.deepEqual(parseNavigationSearch(storySearch), {
    story: '9',
    stop: null,
    view: null,
    tab: null,
    step: null,
    media: null,
  });

  const defaultStepSearch = buildNavigationSearch('?token=x', {
    activeStep: 4,
    defaultFocusedStep: 4,
  });
  assert.equal(defaultStepSearch, 'token=x');
  assert.equal(hasControlledNavigationTarget(defaultStepSearch), false);
});

test('API client sends the share token of the tour page in a header, never in an address', async () => {
  const originalWindow = globalThis.window;
  const originalFetch = globalThis.fetch;
  const requests = [];

  globalThis.window = {
    communityTourData: {
      apiUrl: 'https://example.test/wp-json/community-tour/v1/',
      nonce: 'nonce',
      shareToken: 'share secret',
    },
  };
  globalThis.fetch = async (url, options) => {
    requests.push({ url: String(url), headers: new Headers(options.headers), method: options.method });
    return new Response('{"ok":true}', {
      status: 200,
      headers: { 'content-type': 'application/json' },
    });
  };

  try {
    const { apiDelete, apiGet, apiPost } = await import('../src/api/client.js');

    await apiGet('settings');
    await apiPost('stops/1/stories', { content: 'Hello' });
    await apiDelete('stories/1');

    assert.deepEqual(requests.map((request) => request.method), [undefined, 'POST', 'DELETE']);
    for (const request of requests) {
      assert.equal(new URL(request.url).searchParams.has('token'), false);
      assert.equal(request.headers.get('X-Community-Tour-Token'), 'share secret');
      assert.equal(request.headers.get('X-WP-Nonce'), 'nonce');
    }
  } finally {
    globalThis.window = originalWindow;
    globalThis.fetch = originalFetch;
  }
});

test('API client shares one request between identical concurrent reads', async () => {
  const originalWindow = globalThis.window;
  const originalFetch = globalThis.fetch;
  let fetchCount = 0;

  globalThis.window = {
    communityTourData: { apiUrl: 'https://example.test/wp-json/community-tour/v1/', nonce: 'nonce' },
  };
  globalThis.fetch = async () => {
    fetchCount += 1;
    return new Response('{"ok":true}', {
      status: 200,
      headers: { 'content-type': 'application/json' },
    });
  };

  try {
    const { apiGet } = await import('../src/api/client.js');
    const first = apiGet('tours/1');
    assert.equal(apiGet('tours/1'), first);
    assert.deepEqual(await first, { ok: true });
    assert.equal(fetchCount, 1);

    await apiGet('tours/1');
    assert.equal(fetchCount, 2);
  } finally {
    globalThis.window = originalWindow;
    globalThis.fetch = originalFetch;
  }
});

test('per-tour help links explicitly preserve in-memory token access', () => {
  const app = readFrontend('src/App.jsx');
  const menu = readFrontend('src/components/app/TourMenu.jsx');
  const appViewModel = readFrontend('src/components/app/appViewModel.js');

  assert.match(app, /<TourControls/);
  assert.match(menu, /const accessLinkToken = useTourStore\(\(state\) => state\.accessLinkToken\)/);
  assert.match(menu, /buildTourDocsUrl\(\{/);
  assert.match(appViewModel, /url\.origin === new URL\(currentUrl\)\.origin/);
  assert.match(appViewModel, /url\.searchParams\.set\('token', accessLinkToken\)/);
});

test('service worker keeps authenticated REST data out of CacheStorage', () => {
  const serviceWorker = readFrontend('src/sw.js');
  const viteConfig = readFrontend('vite.config.js');

  assert.doesNotMatch(serviceWorker, /new\s+NetworkFirst/);
  assert.doesNotMatch(serviceWorker, /pathname\.includes\(\s*['"]\/community-tour\/v1\//);
  assert.match(serviceWorker, /caches\.delete\(cacheName\)/);
  assert.match(serviceWorker, /CACHEABLE_TILE_HOSTS/);
  assert.match(serviceWorker, /url\.origin\s*===\s*self\.location\.origin/);
  assert.match(viteConfig, /maximumFileSizeToCacheInBytes:\s*512\s*\*\s*1024/);
});

test('large optional UI and vector-map engines remain dynamic', () => {
  const app = readFrontend('src/App.jsx');
  const map = readFrontend('src/components/TourMap.jsx');
  const viteConfig = readFrontend('vite.config.js');
  const tourContext = readFrontend('src/context/TourContext.jsx');

  for (const component of [
    'StoryModal',
    'StopFullscreenView',
    'TourFullscreenView',
    'ProfileFullscreenView',
    'StorySlideshow',
  ]) {
    assert.match(app, new RegExp(`const ${component} = React\\.lazy`));
  }
  assert.match(map, /const MapLibreTourMap = React\.lazy/);
  assert.match(map, /const GoogleTourMap = React\.lazy/);
  assert.match(map, /import MapUnavailableFallback from/);
  assert.doesNotMatch(map, /map_engine/);
  assert.match(viteConfig, /return 'vendor-maplibre'/);
  assert.doesNotMatch(viteConfig, /vendor-leaflet/);
  assert.match(tourContext, /CRITICAL_LOADING_IMAGE_LIMIT\s*=\s*5/);
  assert.match(tourContext, /getUniqueStopImageUrls\(allStops,\s*CRITICAL_LOADING_IMAGE_LIMIT\)/);
});

test('the lazy tour entry owns its provider graph without cycling through main', () => {
  const main = readFrontend('src/main.jsx');
  const tourApp = readFrontend('src/TourApp.jsx');

  assert.match(main, /import\(['"]\.\/TourApp['"]\)/);
  assert.doesNotMatch(main, /from ['"]\.\/context\/TourContext['"]/);
  assert.doesNotMatch(main, /import\(['"]\.\/App['"]\)/);
  assert.match(tourApp, /import App from ['"]\.\/App['"]/);
  assert.match(tourApp, /import \{ TourProvider \} from ['"]\.\/context\/TourContext['"]/);
  assert.match(tourApp, /<TourProvider tourId=\{tourId\}>/);
});

test('story overlays ascend above the base modal in interaction order', () => {
  const storyModal = readFrontend('src/components/StoryModal.jsx');
  const placementField = readFrontend(
    'src/features/stories/StoryPlacementField.jsx',
  );
  const storyEditDialog = readFrontend(
    'src/features/stories/StoryEditDialog.jsx',
  );
  const imageAnnotator = readFrontend('src/components/ImageAnnotator.jsx');

  assert.match(storyModal, /fixed inset-0 z-\[1000005\]/);
  assert.match(storyEditDialog, /fixed inset-0 z-\[1000010\]/);
  assert.match(placementField, /zIndexClass="z-\[1000012\]"/);
  assert.match(storyModal, /zIndexClass="z-\[1000015\]"/);
  assert.match(imageAnnotator, /fixed inset-0 z-\[1000020\]/);
});

test('dependency declarations match direct runtime and quality-tool imports', () => {
  const packageJson = JSON.parse(readFrontend('package.json'));

  assert.equal(packageJson.dependencies['@tmcw/togeojson'], undefined);
  assert.equal(packageJson.devDependencies['workbox-window'], undefined);
  assert.equal(packageJson.devDependencies.autoprefixer, undefined);
  assert.equal(packageJson.devDependencies.postcss, undefined);
  assert.match(packageJson.devDependencies['workbox-core'], /^\^?7\./);
  assert.match(packageJson.devDependencies.typescript, /^\^?7\./);
  assert.equal(packageJson.scripts.verify.includes('typecheck'), true);
});

test('major dependency migrations remain intentional and source-compatible', () => {
  const packageJson = JSON.parse(readFrontend('package.json'));
  const viteConfig = readFrontend('vite.config.js');
  const richTextEditor = readFrontend('src/components/RichTextEditor.jsx');
  const batchUploadModel = readFrontend(
    'src/components/batch-upload/batchUploadModel.js',
  );
  const creatorMapControls = readFrontend(
    'src/components/admin/tour-creator/CreatorMapControls.jsx',
  );
  const googleMap = readFrontend('src/features/map/GoogleTourMap.jsx');
  const mapLibreMap = readFrontend('src/features/map/MapLibreTourMap.jsx');
  const providerRegistry = readFrontend('src/features/map/providerRegistry.ts');

  assert.match(packageJson.devDependencies.vite, /^\^8\./);
  assert.match(packageJson.devDependencies['@vitejs/plugin-react'], /^\^6\./);
  assert.match(packageJson.dependencies['@tiptap/react'], /^\^3\./);
  assert.match(packageJson.dependencies['@tiptap/starter-kit'], /^\^3\./);
  assert.equal(packageJson.dependencies['@tiptap/extension-link'], undefined);
  assert.equal(packageJson.dependencies['@tiptap/pm'], undefined);
  assert.match(packageJson.dependencies['@turf/distance'], /^\^7\./);
  assert.match(packageJson.dependencies['@turf/length'], /^\^7\./);
  assert.equal(packageJson.dependencies['@maplibre/maplibre-gl-leaflet'], undefined);
  assert.equal(packageJson.dependencies['leaflet.gridlayer.googlemutant'], undefined);
  assert.equal(packageJson.dependencies['@react-leaflet/core'], undefined);
  assert.equal(packageJson.dependencies.leaflet, undefined);
  assert.equal(packageJson.dependencies['react-leaflet'], undefined);
  assert.equal(packageJson.dependencies['@geoman-io/leaflet-geoman-free'], undefined);
  assert.match(packageJson.dependencies['@geoman-io/maplibre-geoman-free'], /^\^0\.10\./);
  assert.match(packageJson.dependencies['lucide-react'], /^\^1\./);
  assert.match(packageJson.dependencies['maplibre-gl'], /^\^6\./);
  assert.match(packageJson.dependencies.pmtiles, /^\^4\./);

  assert.match(viteConfig, /\brolldownOptions:\s*\{/);
  assert.doesNotMatch(viteConfig, /\brollupOptions:\s*\{/);
  assert.match(
    viteConfig,
    /target:\s*\['chrome107',\s*'edge107',\s*'firefox104',\s*'safari16'\]/,
  );

  assert.match(richTextEditor, /\buseEditorState\b/);
  assert.match(richTextEditor, /immediatelyRender:\s*false/);
  assert.match(richTextEditor, /shouldRerenderOnTransaction:\s*false/);
  assert.match(richTextEditor, /!editor\.isDestroyed/);
  assert.match(richTextEditor, /editor\.schema/);
  assert.match(richTextEditor, /StarterKit\.configure\(\{\s*link:/s);
  assert.doesNotMatch(richTextEditor, /from ['"]@tiptap\/extension-link['"]/);
  assert.match(
    richTextEditor,
    /setContent\(value \|\| '',\s*\{\s*emitUpdate:\s*false\s*\}\)/,
  );
  assert.match(batchUploadModel, /import \{\s*distance\s*\} from ['"]@turf\/distance['"]/);
  assert.match(creatorMapControls, /import \{\s*length\s*\} from ['"]@turf\/length['"]/);
  assert.match(googleMap, /overlayClickContainer = containerRef\.current/);
  assert.match(googleMap, /new Map\(overlayClickContainer/);
  assert.doesNotMatch(googleMap, /GoogleMutant/);
  assert.match(mapLibreMap, /await loadMapLibre\(\)/);
  assert.match(mapLibreMap, /new maplibregl\.Map\(\{/);
  assert.match(mapLibreMap, /import\(['"]pmtiles['"]\)/);
  assert.match(providerRegistry, /STADIA_CREDENTIAL_ORIGINS/);
  assert.doesNotMatch(providerRegistry, /allowedOrigins\.has\(parsed\.origin\)/);
});

test('Leaflet is absent from production source and dependency manifests', () => {
  const packageJson = JSON.parse(readFrontend('package.json'));
  const sourceFiles = [];
  const visit = (directory) => {
    for (const entry of fs.readdirSync(directory, { withFileTypes: true })) {
      const absolute = path.join(directory, entry.name);
      if (entry.isDirectory()) {
        visit(absolute);
      } else if (/\.(?:js|jsx|ts|tsx|css)$/.test(entry.name)) {
        sourceFiles.push(absolute);
      }
    }
  };
  visit(path.join(frontendRoot, 'src'));
  const source = sourceFiles
    .map((file) => fs.readFileSync(file, 'utf8'))
    .join('\n');

  assert.equal(packageJson.dependencies.leaflet, undefined);
  assert.equal(packageJson.dependencies['react-leaflet'], undefined);
  assert.equal(packageJson.dependencies['@geoman-io/leaflet-geoman-free'], undefined);
  assert.doesNotMatch(source, /from\s+['"](?:react-)?leaflet['"]/i);
  assert.doesNotMatch(source, /@geoman-io\/leaflet-geoman-free/i);
});

test('new-tab links declare a referrer/opener policy', () => {
  const sourceFiles = fs
    .readdirSync(path.join(frontendRoot, 'src'), { recursive: true })
    .filter((file) => /\.(?:js|jsx)$/.test(file));
  const unsafeLinks = [];

  for (const relativePath of sourceFiles) {
    const source = readFrontend(path.join('src', relativePath));
    const linkPattern = /<a\b(?=[^>]*\btarget="_blank")(?![^>]*\brel=)[^>]*>/gs;
    if (linkPattern.test(source)) unsafeLinks.push(relativePath);
  }

  assert.deepEqual(unsafeLinks, []);
});
