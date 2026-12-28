import assert from 'node:assert/strict';
import { readFile, readdir } from 'node:fs/promises';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const frontendRoot = path.resolve(
  path.dirname(fileURLToPath(import.meta.url)),
  '../..',
);
const assetsRoot = path.resolve(
  frontendRoot,
  '..',
  'wp',
  'community-tour',
  'assets',
);

test('the production build emits and references a self-contained MapLibre 6 worker', async () => {
  const files = await readdir(assetsRoot);
  assert.equal(
    files.some((file) => /leaflet/i.test(file)),
    false,
    'Leaflet must not be present in optimized production assets.',
  );
  const workerFile = files.find((file) => (
    /^maplibre-gl-worker-[A-Za-z0-9_-]+\.js$/.test(file)
  ));
  assert.ok(workerFile, 'Expected a content-addressed MapLibre worker asset.');
  const workerSource = await readFile(path.join(assetsRoot, workerFile), 'utf8');
  assert.doesNotMatch(
    workerSource,
    /^\s*import\s/m,
    'The MapLibre worker must bundle its shared runtime instead of importing an un-emitted sibling.',
  );

  // Small shared files are named after any one of their parts, so all are searched.
  const chunks = files.filter((file) => (
    file.endsWith('.js') && ![workerFile, 'sw.js'].includes(file)
  ));
  assert.ok(
    chunks.some((file) => file.startsWith('MapLibreTourMap-')),
    'Expected a lazy MapLibre adapter chunk.',
  );
  assert.ok(
    chunks.some((file) => file.startsWith('vendor-maplibre-')),
    'Expected a MapLibre vendor chunk.',
  );

  const sources = await Promise.all(chunks.map((file) => (
    readFile(path.join(assetsRoot, file), 'utf8')
  )));
  assert.ok(
    sources.some((source) => source.includes(workerFile)),
    'The emitted MapLibre runtime must configure the content-addressed worker URL.',
  );
});

test('production stylesheets do not make app startup depend on remote imports', async () => {
  const files = (await readdir(assetsRoot)).filter((file) => file.endsWith('.css'));
  assert.ok(files.length > 0, 'Expected production CSS assets.');
  for (const file of files) {
    const source = await readFile(path.join(assetsRoot, file), 'utf8');
    assert.doesNotMatch(
      source,
      /@import\s+(?:url\(\s*)?["']?(?:https?:)?\/\//i,
      `${file} must load without an external font or stylesheet service.`,
    );
  }
});
